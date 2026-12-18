<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;

/**
 * Detects a ManyToMany collection that Doctrine deletes and writes again in
 * full at flush. When the collection is replaced (`$this->tags = new
 * ArrayCollection($tags)`) or cleared and filled again, Doctrine cannot tell
 * which rows changed: it deletes every join row of the owner, then inserts each
 * element again, one statement per row. Changing the loaded collection in place
 * writes only the rows that differ.
 *
 * The SQL shape: `DELETE FROM join_table WHERE owner_id = ?` followed by
 * single-row INSERTs into the same table for the same owner. A DELETE of one
 * row (`WHERE owner_id = ? AND target_id = ?`) is what an in-place change
 * writes, and is left alone.
 */
class CollectionDeleteReinsertAnalyzer implements AnalyzerInterface
{
    private const string DELETE = '/^\s*DELETE\s+FROM\s+[`"]?(\w+)[`"]?\s+WHERE\s+(.+?)\s*;?\s*$/is';

    private const string SINGLE_ROW_INSERT = '/^\s*INSERT\s+INTO\s+[`"]?(\w+)[`"]?\s*\(([^)]*)\)\s*VALUES\s*\(([^()]*)\)\s*;?\s*$/i';

    private const string EQUALITY = '/^\(?\s*(?:[`"]?\w+[`"]?\.)?[`"]?(\w+)[`"]?\s*=\s*\?\s*\)?$/';

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly ?EntityManagerInterface $entityManager = null,
        private readonly int $minReinsertedRows = 5,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $byTable = [];

                foreach ($this->findRewrites($queryDataCollection) as $rewrite) {
                    if (count($rewrite['inserts']) >= $this->minReinsertedRows) {
                        $byTable[$rewrite['table']][] = $rewrite;
                    }
                }

                foreach ($byTable as $table => $rewrites) {
                    yield $this->createIssue((string) $table, $rewrites);
                }
            },
        );
    }

    /**
     * Pairs each DELETE of all the rows of an owner with the INSERTs that put
     * rows back for the same owner.
     *
     * @return list<array{table: string, delete: QueryData, ownerColumns: list<string>, inserts: list<QueryData>}>
     */
    private function findRewrites(QueryDataCollection $queryDataCollection): array
    {
        /** @var list<array{table: string, delete: QueryData, ownerColumns: list<string>, ownerValues: array<string, mixed>|null}> $deletes */
        $deletes = [];
        /** @var array<int, list<QueryData>> $inserts */
        $inserts = [];

        foreach ($queryDataCollection as $queryData) {
            $delete = $this->parseDelete($queryData);
            if (null !== $delete) {
                $deletes[] = [
                    'table'        => $delete['table'],
                    'delete'       => $queryData,
                    'ownerColumns' => array_keys($delete['values']),
                    'ownerValues'  => $delete['hasParams'] ? $delete['values'] : null,
                ];

                continue;
            }

            $insert = $this->parseInsert($queryData);
            if (null === $insert) {
                continue;
            }

            // The latest DELETE wins: a request can rewrite the same owner twice.
            for ($i = count($deletes) - 1; $i >= 0; --$i) {
                if ($this->insertRefillsOwner($insert, $deletes[$i])) {
                    $inserts[$i][] = $queryData;

                    break;
                }
            }
        }

        $rewrites = [];
        foreach ($deletes as $i => $delete) {
            $rewrites[] = [
                'table'        => $delete['table'],
                'delete'       => $delete['delete'],
                'ownerColumns' => $delete['ownerColumns'],
                'inserts'      => $inserts[$i] ?? [],
            ];
        }

        return $rewrites;
    }

    /**
     * @param array{table: string, values: array<string, mixed>, hasParams: bool} $insert
     * @param array{table: string, delete: QueryData, ownerColumns: list<string>, ownerValues: array<string, mixed>|null} $rewrite
     */
    private function insertRefillsOwner(array $insert, array $rewrite): bool
    {
        if (0 !== strcasecmp($insert['table'], $rewrite['table'])) {
            return false;
        }

        // The DELETE must leave columns out: one that names every column removes a single row.
        $insertColumns = array_keys($insert['values']);
        if (count($rewrite['ownerColumns']) >= count($insertColumns)
            || [] !== array_diff($rewrite['ownerColumns'], $insertColumns)) {
            return false;
        }

        if (null === $rewrite['ownerValues'] || !$insert['hasParams']) {
            return true;
        }

        foreach ($rewrite['ownerValues'] as $column => $value) {
            if ((string) $value !== (string) $insert['values'][$column]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{table: string, values: array<string, mixed>, hasParams: bool}|null
     */
    private function parseDelete(QueryData $queryData): ?array
    {
        if (1 !== preg_match(self::DELETE, $queryData->sql, $matches)) {
            return null;
        }

        $columns = [];
        foreach (preg_split('/\s+AND\s+/i', trim($matches[2])) ?: [] as $condition) {
            if (1 !== preg_match(self::EQUALITY, trim($condition), $equality)) {
                return null;
            }

            $columns[] = strtolower($equality[1]);
        }

        return $this->bind($matches[1], $columns, $queryData);
    }

    /**
     * @return array{table: string, values: array<string, mixed>, hasParams: bool}|null
     */
    private function parseInsert(QueryData $queryData): ?array
    {
        if (1 !== preg_match(self::SINGLE_ROW_INSERT, $queryData->sql, $matches)) {
            return null;
        }

        $columns = array_map(
            static fn (string $column): string => strtolower(trim($column, " \t\n`\"")),
            explode(',', $matches[2]),
        );
        $placeholders = array_map(trim(...), explode(',', $matches[3]));

        if (count($columns) !== count($placeholders) || [] !== array_diff($placeholders, ['?'])) {
            return null;
        }

        return $this->bind($matches[1], $columns, $queryData);
    }

    /**
     * @param list<string> $columns
     * @return array{table: string, values: array<string, mixed>, hasParams: bool}
     */
    private function bind(string $table, array $columns, QueryData $queryData): array
    {
        $params    = array_values($queryData->params);
        $hasParams = count($params) === count($columns)
            && [] === array_filter($params, static fn (mixed $param): bool => !is_scalar($param));

        $values = [];
        foreach ($columns as $position => $column) {
            $values[$column] = $hasParams ? $params[$position] : null;
        }

        return ['table' => $table, 'values' => $values, 'hasParams' => $hasParams];
    }

    /**
     * @param list<array{table: string, delete: QueryData, ownerColumns: list<string>, inserts: list<QueryData>}> $rewrites
     */
    private function createIssue(string $table, array $rewrites): PerformanceIssue
    {
        $owners      = count($rewrites);
        $rows        = array_sum(array_map(static fn (array $rewrite): int => count($rewrite['inserts']), $rewrites));
        $association = $this->findAssociation($table, $rewrites[0]['ownerColumns']);

        $description = 1 === $owners
            ? sprintf(Translator::format('Doctrine deleted every row of <code>%s</code> for one owner, then inserted %d rows back one by one.'), htmlspecialchars($table, ENT_NOQUOTES), $rows)
            : sprintf(Translator::format('Doctrine deleted every row of <code>%s</code> for %d owners, then inserted %d rows back one by one.'), htmlspecialchars($table, ENT_NOQUOTES), $owners, $rows);

        $description .= ' ' . (null === $association
            ? Translator::trans('The collection was replaced or cleared before the flush, so Doctrine could not tell which rows changed.')
            : sprintf(Translator::format('<code>%s::$%s</code> was replaced or cleared before the flush, so Doctrine could not tell which rows changed.'), htmlspecialchars($association['entity'], ENT_NOQUOTES), htmlspecialchars($association['field'], ENT_NOQUOTES)));

        $first   = $rewrites[0];
        $queries = [$first['delete'], ...$first['inserts']];

        $issueData = new IssueData(
            type: IssueType::COLLECTION_DELETE_REINSERT->value,
            title: sprintf('Collection Deleted and Reinserted: %s (%d rows)', $table, $rows),
            description: $description,
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/collection_delete_reinsert',
                context: [
                    'table'  => $table,
                    'rows'   => $rows,
                    'owners' => $owners,
                    'entity' => $association['entity'] ?? null,
                    'field'  => $association['field'] ?? null,
                    'target' => $association['target'] ?? null,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::warning(),
                    title: 'Change the collection in place instead of replacing it',
                    tags: ['performance', 'many-to-many', 'collection', 'flush'],
                ),
            ),
            queries: $queries,
            backtrace: $first['delete']->backtrace,
        );

        return new PerformanceIssue($issueData->toArray());
    }

    /**
     * @param list<string> $ownerColumns
     * @return array{entity: string, field: string, target: string}|null
     */
    private function findAssociation(string $table, array $ownerColumns): ?array
    {
        if (null === $this->entityManager) {
            return null;
        }

        try {
            foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
                foreach ($metadata->getAssociationMappings() as $field => $mapping) {
                    if (!$mapping instanceof ManyToManyOwningSideMapping
                        || 0 !== strcasecmp($mapping->joinTable->name, $table)) {
                        continue;
                    }

                    $joinColumns = array_map(
                        static fn ($joinColumn): string => strtolower($joinColumn->name),
                        $mapping->joinTable->joinColumns,
                    );

                    if ([] === array_diff($ownerColumns, $joinColumns)) {
                        return ['entity' => $metadata->getName(), 'field' => (string) $field, 'target' => $mapping->targetEntity];
                    }
                }
            }
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return null;
        }

        return null;
    }
}
