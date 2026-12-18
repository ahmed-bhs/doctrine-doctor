<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\QueryFieldAccessorTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CollectionJoinDetector;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\MappingHelper;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\PaginatorQueryDetector;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\Mapping\ClassMetadata;
use Webmozart\Assert\Assert;

class JoinOptimizationAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    use QueryFieldAccessorTrait;

    public function __construct(
        private readonly CollectionJoinDetector $collectionJoinDetector,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly SqlStructureExtractor $sqlExtractor,
        private readonly int $maxJoinsRecommended = 5,
        private readonly int $maxJoinsCritical = 8,
        private readonly PaginatorQueryDetector $paginatorQueryDetector = new PaginatorQueryDetector(),
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {

                $metadataMap = $this->collectionJoinDetector->buildMetadataMap();
                $seenIssues  = [];

                foreach ($queryDataCollection as $query) {
                    $context = $this->extractQueryContext($query);

                    if (!$this->hasJoin($context['sql'])) {
                        continue;
                    }

                    $joins = $this->extractJoins($context['sql']);

                    if ([] === $joins) {
                        continue;
                    }

                    yield from $this->analyzeQueryJoins($context, $joins, $metadataMap, $seenIssues, $query);
                }
            },
        );
    }

    public function getName(): string
    {
        return 'JOIN Optimization Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects suboptimal JOIN usage: LEFT JOIN on NOT NULL, too many JOINs, unused JOINs';
    }

    /**
     * @return array{sql: string, executionTime: float}
     */
    private function extractQueryContext(array|object $query): array
    {
        $sql = is_array($query) ? ($query['sql'] ?? '') : (is_object($query) && property_exists($query, 'sql') ? $query->sql : '');

        $executionTime = 0.0;
        if (is_array($query)) {
            $executionTime = $query['executionMS'] ?? 0;
        } elseif (is_object($query) && property_exists($query, 'executionTime') && null !== $query->executionTime) {
            $executionTime = $query->executionTime->inMilliseconds();
        }

        return [
            'sql'           => $sql,
            'executionTime' => $executionTime,
        ];
    }

    /**
     * @param array{sql: string, executionTime: float} $context
     * @param array<mixed> $joins
     * @param array<mixed> $metadataMap
     * @param array<string, bool> $seenIssues
     * @return \Generator<PerformanceIssue>
     */
    private function analyzeQueryJoins(array $context, array $joins, array $metadataMap, array &$seenIssues, array|object $query): \Generator
    {
        yield from $this->checkAndYieldTooManyJoins($context, $joins, $seenIssues, $query);

        yield from $this->checkAndYieldJoinIssues($context, $joins, $metadataMap, $seenIssues, $query);
    }

    /**
     * @param array{sql: string, executionTime: float} $context
     * @param array<mixed> $joins
     * @param array<string, bool> $seenIssues
     * @return \Generator<PerformanceIssue>
     */
    private function checkAndYieldTooManyJoins(array $context, array $joins, array &$seenIssues, array|object $query): \Generator
    {
        $tooManyJoins = $this->checkTooManyJoins($context['sql'], $joins, $context['executionTime'], $query);

        if ($tooManyJoins instanceof PerformanceIssue) {
            $key = $this->buildIssueKey($tooManyJoins);

            if (!isset($seenIssues[$key])) {
                $seenIssues[$key] = true;
                yield $tooManyJoins;
            }
        }
    }

    /**
     * @param array{sql: string, executionTime: float} $context
     * @param array<mixed> $joins
     * @param array<mixed> $metadataMap
     * @param array<string, bool> $seenIssues
     * @return \Generator<PerformanceIssue>
     */
    private function checkAndYieldJoinIssues(array $context, array $joins, array $metadataMap, array &$seenIssues, array|object $query): \Generator
    {
        foreach ($joins as $join) {
            yield from $this->checkAndYieldSuboptimalJoin($join, $metadataMap, $context, $seenIssues, $query);
            yield from $this->checkAndYieldUnusedJoin($join, $context['sql'], $seenIssues, $query);
        }
    }

    /**
     * @param array<mixed> $join
     * @param array<mixed> $metadataMap
     * @param array{sql: string, executionTime: float} $context
     * @param array<string, bool> $seenIssues
     * @return \Generator<PerformanceIssue>
     */
    private function checkAndYieldSuboptimalJoin(array $join, array $metadataMap, array $context, array &$seenIssues, array|object $query): \Generator
    {
        $suboptimalJoin = $this->checkSuboptimalJoinType($join, $metadataMap, $context['sql'], $context['executionTime'], $query);

        if ($suboptimalJoin instanceof PerformanceIssue) {
            $key = $this->buildIssueKey($suboptimalJoin);

            if (!isset($seenIssues[$key])) {
                $seenIssues[$key] = true;
                yield $suboptimalJoin;
            }
        }
    }

    /**
     * @param array<mixed> $join
     * @param array<string, bool> $seenIssues
     * @return \Generator<PerformanceIssue>
     */
    private function checkAndYieldUnusedJoin(array $join, string $sql, array &$seenIssues, array|object $query): \Generator
    {
        $unusedJoin = $this->checkUnusedJoin($join, $sql, $query);

        if ($unusedJoin instanceof PerformanceIssue) {
            $key = $this->buildIssueKey($unusedJoin);

            if (!isset($seenIssues[$key])) {
                $seenIssues[$key] = true;
                yield $unusedJoin;
            }
        }
    }

    private function buildIssueKey(PerformanceIssue $performanceIssue): string
    {
        $data = $performanceIssue->getData();
        $table = $data['table'] ?? '';
        Assert::string($table, 'Table must be a string');

        return $performanceIssue->getTitle() . '|' . $table;
    }

    private function hasJoin(string $sql): bool
    {
        return $this->sqlExtractor->hasJoin($sql);
    }

    private function extractJoins(string $sql): array
    {
        $parsedJoins = $this->sqlExtractor->extractJoins($sql);

        $joins = [];

        foreach ($parsedJoins as $join) {
            $tableName = $join['table'];
            $alias = $join['alias'];

            if (null === $alias) {
                if (1 === preg_match('/\b' . preg_quote($tableName, '/') . '\.\w+/i', $sql)) {
                    $alias = $tableName;
                }
            }

            $joins[] = [
                'type'       => $join['type'],
                'table'      => $tableName,
                'alias'      => $alias,
                'full_match' => $join['type'] . ' JOIN ' . $tableName . (null !== $join['alias'] ? ' ' . $join['alias'] : ''),
            ];
        }

        return $joins;
    }

    private function checkTooManyJoins(string $sql, array $joins, float $executionTime, array|object $query): ?PerformanceIssue
    {
        $joinCount = count($joins);

        if ($joinCount <= $this->maxJoinsRecommended) {
            return null;
        }

        $severity = $joinCount > $this->maxJoinsCritical ? 'critical' : 'warning';

        $backtrace = $this->extractBacktrace($query);

        $performanceIssue = new PerformanceIssue([
            'query'           => $this->truncateQuery($sql),
            'join_count'      => $joinCount,
            'max_recommended' => $this->maxJoinsRecommended,
            'execution_time'  => $executionTime,
            'queries'         => [$query],
            'backtrace'       => $backtrace,
        ]);

        $performanceIssue->setSeverity($severity);
        $performanceIssue->setTitle(sprintf('Too Many JOINs in Single Query (%d tables)', $joinCount));
        $performanceIssue->setMessage(
            sprintf('The query joins %d tables (recommended: %d max). ', $joinCount, $this->maxJoinsRecommended) .
            'The database has more join orders to plan and returns wider rows for Doctrine to hydrate.',
        );
        $performanceIssue->setSuggestion($this->createTooManyJoinsSuggestion($joinCount, $sql));

        return $performanceIssue;
    }

    /**
     * @param array<string, ClassMetadata> $metadataMap
     */
    private function checkSuboptimalJoinType(
        array $join,
        array $metadataMap,
        string $sql,
        float $executionTime,
        array|object $query,
    ): ?PerformanceIssue {
        $tableName = $join['table'];
        $joinType  = $join['type'];

        $metadata = $metadataMap[$tableName] ?? null;

        if (null === $metadata) {
            return null;
        }

        if ('LEFT' === $joinType) {
            $fromTable = $this->collectionJoinDetector->extractFromTable($sql, $metadataMap);

            if (null === $fromTable) {
                return null;
            }

            $isCollection = $this->collectionJoinDetector->isCollectionJoin($join, $metadataMap, $sql, $fromTable);

            if ($isCollection) {
                return null;
            }

            $isNullable = $this->isJoinNullable($join, $sql, $metadata, $metadataMap);

            if (false === $isNullable && !$this->whereRejectsNullOf($join['alias'] ?? $tableName, $sql)) {
                return $this->createLeftJoinOnNotNullIssue($join, $metadata, $sql, $executionTime, $query);
            }
        }

        return null;
    }

    /**
     * Whether a row of the other side can lack a joined row. Only a NOT NULL foreign key held by another table of the
     * query and pointing to the joined entity guarantees a match. A NOT NULL key held by the joined table itself (the
     * inverse side of a OneToOne, such as an avatar that belongs to a user) says nothing about the other side: a user
     * may have no avatar, and the LEFT JOIN is needed.
     *
     * @param array<string, ClassMetadata<object>> $metadataMap
     */
    private function isJoinNullable(array $join, string $sql, ClassMetadata $joinedMetadata, array $metadataMap): ?bool
    {
        $columnsInOnClause = $this->extractColumnsInOnClause($join, $sql);
        if ([] === $columnsInOnClause || $this->startsFromLeftJoinedTable($join, $sql)) {
            return null;
        }

        $bestMatch = null;
        $bestMatchCount = 0;
        $ownerTables = $this->tablesOnTheOtherSideOf($join, $sql);

        foreach ($metadataMap as $ownerMetadata) {
            if ($ownerMetadata === $joinedMetadata) {
                continue;
            }

            // Many entities hold a user_id: only the table the ON clause starts from decides, whatever the order of the mapping.
            if ([] !== $ownerTables && !in_array(strtolower($ownerMetadata->getTableName()), $ownerTables, true)) {
                continue;
            }

            foreach ($ownerMetadata->getAssociationMappings() as $associationMapping) {
                if (!is_a($joinedMetadata->getName(), (string) MappingHelper::getString($associationMapping, 'targetEntity'), true)) {
                    continue;
                }

                $joinColumns = $this->normalizeJoinColumns($associationMapping);
                if ([] === $joinColumns) {
                    continue;
                }

                [$matchedColumns, $allNullable] = $this->matchJoinColumns($joinColumns, $columnsInOnClause);

                if ($matchedColumns === count($joinColumns) && $matchedColumns > $bestMatchCount) {
                    $bestMatchCount = $matchedColumns;
                    $bestMatch = $allNullable;
                }
            }
        }

        return $bestMatch;
    }

    /**
     * The tables of the other aliases the ON clause names: "LEFT JOIN b ON a.b_id = b.id" gives the table of a.
     *
     * @return list<string>
     */
    private function tablesOnTheOtherSideOf(array $join, string $sql): array
    {
        $onClause = (string) $this->sqlExtractor->extractJoinOnClause($sql, (string) $join['full_match']);
        preg_match_all('/\\b(\\w+)\\.\\w+/', $onClause, $aliases);

        $tablesByAlias = [];
        foreach ($this->sqlExtractor->extractAllTables($sql) as $table) {
            $tablesByAlias[strtolower((string) ($table['alias'] ?? $table['table']))] = strtolower($table['table']);
        }

        $tables = [];
        foreach (array_unique($aliases[1]) as $alias) {
            if (strtolower($alias) !== strtolower((string) ($join['alias'] ?? '')) && isset($tablesByAlias[strtolower($alias)])) {
                $tables[] = $tablesByAlias[strtolower($alias)];
            }
        }

        return $tables;
    }

    /**
     * "LEFT JOIN a ... LEFT JOIN b ON a.b_id = b.id": a may be missing, so b must stay a LEFT JOIN even when a.b_id is
     * NOT NULL. An INNER JOIN there would drop the rows without a, and cancel the first LEFT JOIN.
     */
    private function startsFromLeftJoinedTable(array $join, string $sql): bool
    {
        $onClause = (string) $this->sqlExtractor->extractJoinOnClause($sql, (string) $join['full_match']);
        preg_match_all('/\\b(\\w+)\\.\\w+/', $onClause, $aliases);
        return array_any(array_unique($aliases[1]), fn ($alias) => $alias !== ($join['alias'] ?? null) && 1 === preg_match('/\\bLEFT\\s+(?:OUTER\\s+)?JOIN\\s+\\S+\\s+(?:AS\\s+)?' . preg_quote($alias, '/') . '\\b/i', $sql));
    }

    /**
     * A later INNER JOIN on the joined table, or a WHERE condition on it that every row must meet, drops the rows the
     * LEFT JOIN kept without a match: the database already runs it as an INNER JOIN, and changing the keyword gains nothing.
     */
    private function whereRejectsNullOf(string $alias, string $sql): bool
    {
        $column = '\b' . preg_quote($alias, '/') . '\.\w+';
        if (1 === preg_match('/\bINNER\s+JOIN\s+\w+(?:\s+\w+)?\s+ON\s+(?:(?!\bJOIN\b|\bWHERE\b).)*?' . $column . '/is', $sql)) {
            return true;
        }
        if (1 !== preg_match('/\bWHERE\b(.+?)(?:\bGROUP\s+BY\b|\bHAVING\b|\bORDER\s+BY\b|\bLIMIT\b|$)/is', $sql, $where)) {
            return false;
        }

        // A bracketed group with OR or IS NULL may let the row through: only the conditions outside such groups count.
        $required = $where[1];
        do {
            $required = (string) preg_replace('/\([^()]*\b(?:OR|IS\s+NULL|COALESCE|IFNULL)\b[^()]*\)/i', '1', $required, -1, $count);
        } while ($count > 0);

        return 1 !== preg_match('/\bOR\b|\bIS\s+NULL\b|\bCOALESCE\b|\bIFNULL\b/i', $required)
            && 1 === preg_match('/' . $column . '/i', $required);
    }

    private function createLeftJoinOnNotNullIssue(
        array $join,
        ClassMetadata $classMetadata,
        string $sql,
        float $executionTime,
        array|object $query,
    ): PerformanceIssue {
        $entityClass = $classMetadata->getName();
        $tableName   = $join['table'];

        $performanceIssue = new PerformanceIssue([
            'query'          => $this->truncateQuery($sql),
            'join_type'      => 'LEFT',
            'table'          => $tableName,
            'entity'         => $entityClass,
            'execution_time' => $executionTime,
            'queries'        => [$query],
            'backtrace'      => $this->extractBacktrace($query),
            'joins'          => $this->collectionJoinDetector->joinSources($sql, [$join['alias'] ?? $tableName]),
        ]);

        $performanceIssue->setSeverity('critical');
        $performanceIssue->setTitle('Suboptimal LEFT JOIN on NOT NULL Relation');
        $performanceIssue->setMessage(
            sprintf('The query uses LEFT JOIN on table <code>%s</code> although the foreign key is NOT NULL. ', htmlspecialchars((string) $tableName, ENT_NOQUOTES)) .
            'LEFT JOIN limits the join orders the database can choose, with no row it could add.',
        );
        $performanceIssue->setSuggestion($this->createLeftJoinSuggestion($join, $entityClass, $tableName));

        return $performanceIssue;
    }

    private function checkUnusedJoin(array $join, string $sql, array|object $query): ?PerformanceIssue
    {
        $alias = $join['alias'];

        if (null === $alias) {
            return null;
        }

        if ($this->paginatorQueryDetector->isPaginatorQuery($this->extractBacktrace($query))) {
            return null;
        }

        if (!$this->sqlExtractor->isAliasUsedInQuery($sql, $alias, (string) $join['full_match'])) {
            $backtrace = $this->extractBacktrace($query);

            $performanceIssue = new PerformanceIssue([
                'query'     => $this->truncateQuery($sql),
                'join_type' => $join['type'],
                'table'     => $join['table'],
                'alias'     => $alias,
                'queries'   => [$query],
                'backtrace' => $backtrace,
                'joins'     => $this->collectionJoinDetector->joinSources($sql, [$alias]),
            ]);

            $performanceIssue->setSeverity('warning');
            $performanceIssue->setTitle('Unused JOIN Detected');
            $performanceIssue->setMessage(
                sprintf('The query performs %s JOIN on table <code>%s</code> (alias <code>%s</code>) but never reads from it. ', $join['type'], htmlspecialchars((string) $join['table'], ENT_NOQUOTES), htmlspecialchars((string) $alias, ENT_NOQUOTES)) .
                'The database still executes the join for every row.',
            );
            $performanceIssue->setSuggestion($this->createUnusedJoinSuggestion($join));

            return $performanceIssue;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractColumnsInOnClause(array $join, string $sql): array
    {
        $onClause = $this->sqlExtractor->extractJoinOnClause($sql, (string) $join['full_match']);
        if (null === $onClause) {
            return [];
        }

        preg_match_all('/(?:\w+\.)?(\w+)\s*=/', $onClause, $matches);

        return array_map(strtolower(...), $matches[1]);
    }

    /**
     * @return list<object|array<string, mixed>>
     */
    private function normalizeJoinColumns(object|array $associationMapping): array
    {
        $joinColumns = is_object($associationMapping)
            ? ($associationMapping->joinColumns ?? null)
            : ($associationMapping['joinColumns'] ?? null);

        if (null === $joinColumns) {
            return [];
        }

        Assert::isIterable($joinColumns, 'joinColumns must be iterable');

        $normalizedJoinColumns = is_array($joinColumns) ? $joinColumns : iterator_to_array($joinColumns);

        return array_values($normalizedJoinColumns);
    }

    /**
     * @param list<object|array<string, mixed>> $joinColumns
     * @param list<string> $columnsInOnClause
     *
     * @return array{int, bool}
     */
    private function matchJoinColumns(array $joinColumns, array $columnsInOnClause): array
    {
        $matchedColumns = 0;
        $allNullable = true;

        foreach ($joinColumns as $joinColumn) {
            $columnName = is_object($joinColumn) ? ($joinColumn->name ?? null) : ($joinColumn['name'] ?? null);
            if (null === $columnName) {
                continue;
            }

            if (!in_array(strtolower((string) $columnName), $columnsInOnClause, true)) {
                continue;
            }

            ++$matchedColumns;

            $isNullable = is_object($joinColumn) ? ($joinColumn->nullable ?? true) : ($joinColumn['nullable'] ?? true);
            if (false === $isNullable) {
                $allNullable = false;
            }
        }

        return [$matchedColumns, $allNullable];
    }

    private function createTooManyJoinsSuggestion(int $joinCount, string $sql): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/join_too_many',
            context: [
                'join_count' => $joinCount,
                'sql'        => $this->truncateQuery($sql),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: $joinCount > 8 ? Severity::critical() : Severity::warning(),
                title: sprintf('Too Many JOINs in Single Query (%d tables)', $joinCount),
                tags: ['performance', 'join', 'query'],
            ),
        );
    }

    private function createLeftJoinSuggestion(array $join, string $entityClass, string $tableName): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/join_left_on_not_null',
            context: [
                'table'  => $tableName,
                'alias'  => $join['alias'],
                'entity' => $entityClass,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::critical(),
                title: 'Suboptimal LEFT JOIN on NOT NULL Relation',
                tags: ['performance', 'join', 'optimization'],
            ),
        );
    }

    private function createUnusedJoinSuggestion(array $join): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/join_unused',
            context: [
                'type'  => $join['type'],
                'table' => $join['table'],
                'alias' => $join['alias'],
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::warning(),
                title: 'Unused JOIN Detected',
                tags: ['performance', 'join', 'unused'],
            ),
        );
    }

    private function truncateQuery(string $sql, int $maxLength = 200): string
    {
        if (strlen($sql) <= $maxLength) {
            return $sql;
        }

        return substr($sql, 0, $maxLength) . '...';
    }
}
