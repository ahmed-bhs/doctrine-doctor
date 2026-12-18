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
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlParserCache;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use PhpMyAdmin\SqlParser\Statements\DeleteStatement;
use PhpMyAdmin\SqlParser\Statements\UpdateStatement;

/**
 * Detects an UPDATE or DELETE without a WHERE clause: it changes or removes
 * every row of the table. In a web request it is rarely meant; it usually comes
 * from a QueryBuilder whose WHERE is added only when a filter is set
 * (`if ($ids) { $qb->where(...) }`), or from a DQL bulk query written for a
 * script and reused.
 *
 * Left alone: a multi-table write filtered by its JOIN, a DELETE with a LIMIT
 * (a purge in batches), and the temporary tables Doctrine writes for a bulk
 * query on class table inheritance.
 */
class WriteWithoutWhereAnalyzer implements AnalyzerInterface
{
    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                /** @var array<string, array{kind: 'UPDATE'|'DELETE', table: string, queries: list<QueryData>}> $groups */
                $groups = [];

                foreach ($queryDataCollection as $queryData) {
                    $write = $this->unfilteredWrite($queryData->sql);
                    if (null === $write) {
                        continue;
                    }

                    $key = $write['kind'] . ':' . strtolower($write['table']);
                    $groups[$key] ??= ['kind' => $write['kind'], 'table' => $write['table'], 'queries' => []];
                    $groups[$key]['queries'][] = $queryData;
                }

                foreach ($groups as $group) {
                    yield $this->createIssue($group['kind'], $group['table'], $group['queries']);
                }
            },
        );
    }

    /**
     * @return array{kind: 'UPDATE'|'DELETE', table: string}|null
     */
    private function unfilteredWrite(string $sql): ?array
    {
        $trimmed = ltrim($sql);
        if (1 !== preg_match('/^(UPDATE|DELETE)\b/i', $trimmed)) {
            return null;
        }

        // A JOIN filters the rows of a multi-table write; LIMIT bounds a purge in batches.
        if (1 === preg_match('/\b(JOIN|LIMIT)\b/i', $trimmed)) {
            return null;
        }

        try {
            $statement = SqlParserCache::parse($trimmed)->statements[0] ?? null;
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return null;
        }

        if ($statement instanceof UpdateStatement) {
            $kind   = 'UPDATE';
            $tables = $statement->tables ?? [];
        } elseif ($statement instanceof DeleteStatement) {
            $kind   = 'DELETE';
            $tables = $statement->from ?? [];
        } else {
            return null;
        }

        if ([] !== ($statement->where ?? []) || 1 !== count($tables)) {
            return null;
        }

        $table = (string) ($tables[0]->table ?? '');

        // Doctrine fills and empties these for a bulk DQL query on class table inheritance.
        if ('' === $table || str_ends_with(strtolower($table), '_id_tmp')) {
            return null;
        }

        return ['kind' => $kind, 'table' => $table];
    }

    /**
     * @param 'UPDATE'|'DELETE' $kind
     * @param list<QueryData>   $queries
     */
    private function createIssue(string $kind, string $table, array $queries): IntegrityIssue
    {
        $isDelete = 'DELETE' === $kind;
        $severity = $isDelete ? Severity::critical() : Severity::warning();

        $description = $isDelete
            ? sprintf(Translator::format('A DELETE without WHERE removed every row of %s.'), DescriptionHighlighter::code($table))
            : sprintf(Translator::format('An UPDATE without WHERE changed every row of %s.'), DescriptionHighlighter::code($table));
        $description .= ' ' . Translator::trans('In a request this is rarely meant: it usually comes from a QueryBuilder that adds its WHERE only when a filter is set, or from a bulk query written for a script.');

        $issueData = new IssueData(
            type: IssueType::WRITE_WITHOUT_WHERE->value,
            title: sprintf('%s Without WHERE: %s', $kind, $table),
            description: $description,
            severity: $severity,
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/write_without_where',
                context: [
                    'kind'  => $kind,
                    'table' => $table,
                    'sql'   => $queries[0]->sql,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: $severity,
                    title: 'Refuse a bulk write that has no condition',
                    tags: ['integrity', 'data-loss', 'dql', 'bulk'],
                ),
            ),
            queries: $queries,
            backtrace: $queries[0]->backtrace,
        );

        return new IntegrityIssue($issueData->toArray());
    }
}
