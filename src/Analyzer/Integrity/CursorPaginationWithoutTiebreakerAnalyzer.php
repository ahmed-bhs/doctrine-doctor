<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Flags cursor (keyset) pagination whose sort does not identify a row: `WHERE created_at < ?
 * ORDER BY created_at DESC LIMIT 50`. Two rows with the same created_at sit on both sides of a
 * page boundary, so the next page skips one of them (with <) or shows it again (with <=).
 * Adding a unique column, such as the id, to the ORDER BY and to the cursor makes the order total.
 */
class CursorPaginationWithoutTiebreakerAnalyzer implements AnalyzerInterface
{
    /** @var array<string, ClassMetadata<object>>|null */
    private ?array $metadataByTable = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly SqlStructureExtractor $sqlExtractor = new SqlStructureExtractor(),
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seen = [];

                foreach ($queryDataCollection->onlySelects() as $queryData) {
                    // A page needs a LIMIT and a sort: test the text before parsing the query.
                    if (false === stripos($queryData->sql, 'LIMIT') || false === stripos($queryData->sql, 'ORDER BY')) {
                        continue;
                    }
                    $key = $this->sqlExtractor->normalizeQuery($queryData->sql);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;

                    $issue = $this->analyzeQuery($queryData);
                    if (null !== $issue) {
                        yield $issue;
                    }
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Cursor Pagination Without Tiebreaker Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects cursor pagination sorted on a column that does not identify a row, which skips or repeats rows at page boundaries';
    }

    private function analyzeQuery(QueryData $queryData): ?IntegrityIssue
    {
        $sql = $queryData->sql;
        if (!$this->sqlExtractor->hasLimit($sql)) {
            return null;
        }

        $mainTable = $this->sqlExtractor->extractMainTable($sql);
        $orderBy = $this->sqlExtractor->extractOrderBy($sql);
        if (null === $mainTable || null === $orderBy) {
            return null;
        }

        // A page after the first one: rows that tie on the sort can move between pages from one query to the next.
        if (1 === preg_match('/\bOFFSET\s+[1-9]/i', $sql)) {
            $sortColumns = $this->mainTableSortColumns($orderBy, $mainTable['alias'], untilAnotherTable: false);
            $metadata = $this->metadataFor($mainTable['table']);
            if (null === $metadata || $this->identifiesARow($metadata, $sortColumns)) {
                return null;
            }

            return $this->createOffsetIssue($queryData, $mainTable['table'], $sortColumns, $orderBy, $metadata);
        }

        $sortColumns = $this->mainTableSortColumns($orderBy, $mainTable['alias']);
        if ([] === $sortColumns) {
            return null;
        }

        $cursorColumn = $sortColumns[0];
        if (!$this->hasRangeCondition($sql, $cursorColumn)) {
            return null;
        }

        $metadata = $this->metadataFor($mainTable['table']);
        if (null === $metadata || $this->identifiesARow($metadata, $sortColumns)) {
            return null;
        }

        return $this->createIssue($queryData, $mainTable['table'], $sortColumns, $metadata);
    }

    /**
     * Column names of the ORDER BY that belong to the main table, in order. A sort on another
     * table (a joined column, an expression) ends the list: what follows cannot break ties of the main rows.
     *
     * @return list<string>
     */
    private function mainTableSortColumns(string $orderBy, ?string $alias, bool $untilAnotherTable = true): array
    {
        $columns = [];
        foreach (explode(',', $orderBy) as $item) {
            $expression = trim((string) preg_replace('/\s+(ASC|DESC)\b.*$/i', '', trim($item)));
            $ofMainTable = 1 === preg_match('/^(?:(\w+)\.)?`?(\w+)`?$/', $expression, $match)
                && ('' === $match[1] || null === $alias || 0 === strcasecmp($match[1], $alias));
            if (!$ofMainTable) {
                if ($untilAnotherTable) {
                    break;
                }
                continue;
            }
            $columns[] = $match[2];
        }

        return $columns;
    }

    /**
     * The WHERE compares the first sort column with a value using < > <= or >=: the shape of a cursor.
     */
    private function hasRangeCondition(string $sql, string $column): bool
    {
        $where = stristr($sql, ' WHERE ');
        if (false === $where) {
            return false;
        }
        $where = (string) preg_replace('/\b(ORDER\s+BY|GROUP\s+BY|LIMIT)\b.*$/is', '', $where);

        return 1 === preg_match('/(?<![\w$])(?:\w+\.)?`?' . preg_quote($column, '/') . '`?\s*(?:<=|>=|<(?!>)|>)\s*(?:\?|:\w+|\$\d+|\'|\d)/i', $where);
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string> $sortColumns
     */
    private function identifiesARow(ClassMetadata $metadata, array $sortColumns): bool
    {
        $sorted = array_map(strtolower(...), $sortColumns);
        $covers = static fn (array $columns): bool => [] !== $columns
            && [] === array_diff(array_map(strtolower(...), $columns), $sorted);

        if ($covers($metadata->getIdentifierColumnNames())) {
            return true;
        }

        foreach ($metadata->getFieldNames() as $field) {
            if ($metadata->isUniqueField($field) && \in_array(strtolower($metadata->getColumnName($field)), $sorted, true)) {
                return true;
            }
        }

        foreach ($metadata->table['uniqueConstraints'] ?? [] as $constraint) {
            $columns = $constraint['columns'] ?? array_map($metadata->getColumnName(...), $constraint['fields'] ?? []);
            if ($covers($columns)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ClassMetadata<object>|null
     */
    private function metadataFor(string $table): ?ClassMetadata
    {
        if (null === $this->metadataByTable) {
            $this->metadataByTable = [];
            foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
                if (!$metadata->isMappedSuperclass && !$metadata->isEmbeddedClass) {
                    $this->metadataByTable[strtolower($metadata->getTableName())] ??= $metadata;
                }
            }
        }

        return $this->metadataByTable[strtolower($table)] ?? null;
    }

    /**
     * @param list<string> $sortColumns
     * @param ClassMetadata<object> $metadata
     */
    private function createIssue(QueryData $queryData, string $table, array $sortColumns, ClassMetadata $metadata): IntegrityIssue
    {
        $cursor = $sortColumns[0];
        $identifier = $metadata->getIdentifierColumnNames()[0] ?? 'id';

        $issueData = new IssueData(
            type: IssueType::CURSOR_PAGINATION_WITHOUT_TIEBREAKER->value,
            title: sprintf('Cursor Pagination on Non-Unique Column %s.%s', $table, $cursor),
            description: sprintf(
                'The page starts after a value of <code>%s.%s</code> and is sorted on (%s), which does not identify a row. '
                . 'Rows sharing the same value at a page boundary are skipped by the next page, or shown twice.',
                htmlspecialchars($table, ENT_QUOTES),
                htmlspecialchars($cursor, ENT_QUOTES),
                implode(', ', array_map(DescriptionHighlighter::code(...), $sortColumns)),
            ),
            severity: Severity::warning(),
            suggestion: $this->createSuggestion($metadata, $sortColumns, $identifier),
            queries: [$queryData],
            backtrace: $queryData->backtrace,
        );

        return new IntegrityIssue($issueData->toArray());
    }

    /**
     * @param list<string> $sortColumns
     * @param ClassMetadata<object> $metadata
     */
    private function createOffsetIssue(QueryData $queryData, string $table, array $sortColumns, string $orderBy, ClassMetadata $metadata): IntegrityIssue
    {
        $sort = [] !== $sortColumns ? implode(', ', $sortColumns) : trim((string) preg_replace('/\s+(ASC|DESC)\b/i', '', $orderBy));
        $identifier = $metadata->getIdentifierColumnNames()[0] ?? 'id';
        $firstField = $sortColumns[0] ?? null;

        $issueData = new IssueData(
            type: IssueType::OFFSET_PAGINATION_WITHOUT_TIEBREAKER->value,
            title: sprintf('Offset Pagination on Non-Unique Sort: %s (%s)', $table, $sort),
            description: sprintf(
                'This page of <code>%s</code> is sorted on (%s), which does not identify a row. '
                . 'The database may order rows that tie differently from one page to the next: some are shown twice, others never.',
                htmlspecialchars($table, ENT_QUOTES),
                htmlspecialchars($sort, ENT_QUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/offset_pagination_without_tiebreaker',
                context: [
                    'entity'           => $metadata->getName(),
                    'sort_field'       => null === $firstField ? null : $this->safely($metadata->getFieldForColumn(...), $firstField),
                    'identifier_field' => $this->safely($metadata->getFieldForColumn(...), $identifier),
                    'direction'        => 1 === preg_match('/^[^,]*\bDESC\b/i', $orderBy) ? 'DESC' : 'ASC',
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'End the sort with a unique column',
                    tags: ['integrity', 'pagination', 'offset'],
                ),
            ),
            queries: [$queryData],
            backtrace: $queryData->backtrace,
        );

        return new IntegrityIssue($issueData->toArray());
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param list<string> $sortColumns
     */
    private function createSuggestion(ClassMetadata $metadata, array $sortColumns, string $identifier): SuggestionInterface
    {
        $fieldOf = static fn (string $column): string => $metadata->getFieldForColumn($column);

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/cursor_pagination_without_tiebreaker',
            context: [
                'entity'           => $metadata->getName(),
                'cursor_field'     => $this->safely($fieldOf, $sortColumns[0]),
                'identifier_field' => $this->safely($fieldOf, $identifier),
                'cursor_paginator' => class_exists(\Doctrine\ORM\Tools\Pagination\CursorPaginator::class),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::warning(),
                title: 'Add a unique column to the sort and to the cursor',
                tags: ['integrity', 'pagination', 'cursor', 'keyset'],
            ),
        );
    }

    /**
     * @param callable(string): string $fieldOf
     */
    private function safely(callable $fieldOf, string $column): string
    {
        try {
            return $fieldOf($column);
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return $column;
        }
    }
}
