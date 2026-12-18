<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\QueryColumnExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlNormalizationCache;
use AhmedBhs\DoctrineDoctor\Issue\MissingIndexIssue;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\DatabasePlatformDetector;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Index;
use Psr\Log\LoggerInterface;
use Webmozart\Assert\Assert;

/**
 * Analyzes queries for missing indexes using EXPLAIN.
 * Platform compatibility:
 * - MySQL: Full support - EXPLAIN analysis
 * - MariaDB: Full support - EXPLAIN analysis
 * - PostgreSQL: Full support - EXPLAIN analysis (different output format)
 * - Doctrine DBAL: 2.x and 3.x+ compatible
 */
class MissingIndexAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    /** @var array<string, int> */
    private array $sqliteRowCountCache = [];

    /**
     * @var array<string, list<Index>>
     */
    private array $tableIndexesCache = [];

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly Connection $connection,
        private readonly MissingIndexAnalyzerConfig $missingIndexAnalyzerConfig = new MissingIndexAnalyzerConfig(),
        private readonly ?DatabasePlatformDetector $databasePlatformDetector = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly QueryColumnExtractor $queryColumnExtractor = new QueryColumnExtractor(),
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                if (!$this->missingIndexAnalyzerConfig->enabled) {
                    return;
                }

                $debugStats    = $this->initializeDebugStats($queryDataCollection->count());
                $queriesArray  = $queryDataCollection->toArray();
                $queryPatterns = $this->collectQueryPatterns($queriesArray);
                $queriesToExplain = $this->selectQueriesToExplain($queriesArray, $queryPatterns, $debugStats);

                yield from $this->analyzeSelectedQueries($queriesToExplain, $debugStats);

                $this->finalizeDebugStats($debugStats);
            },
        );
    }

    /**
     * Initialize debug statistics.
     * @return array<string, int|float|array<mixed>>
     */
    private function initializeDebugStats(int $totalQueries): array
    {
        return [
            'total_queries'      => $totalQueries,
            'slow_queries'       => 0,
            'repetitive_queries' => 0,
            'explain_attempts'   => 0,
            'explain_success'    => 0,
            'index_suggestions'  => 0,
            'max_execution_time' => 0,
        ];
    }

    /**
     * Collect query patterns for repetition detection.
     * @param array<QueryData> $queriesArray
     * @return array<string, array{count: int, sample_query: QueryData}>
     */
    private function collectQueryPatterns(array $queriesArray): array
    {
        $queryPatterns = [];

        foreach ($queriesArray as $queryArray) {
            $pattern = $this->normalizeQuery($queryArray->sql);

            $queryPatterns[$pattern] ??= [
                'count'        => 0,
                'sample_query' => $queryArray,
            ];

            ++$queryPatterns[$pattern]['count'];
        }

        return $queryPatterns;
    }

    /**
     * Select queries that need EXPLAIN analysis.
     * @param array<QueryData> $queriesArray
     * @param array<string, array{count: int, sample_query: QueryData}> $queryPatterns
     * @param array<string, int|float|array<mixed>> $debugStats
     * @return array<string, QueryData>
     */
    private function selectQueriesToExplain(array $queriesArray, array $queryPatterns, array &$debugStats): array
    {
        $queriesToExplain = [];

        foreach ($queriesArray as $queryArray) {
            $executionTime = $queryArray->executionTime->inMilliseconds();
            $maxTime       = $debugStats['max_execution_time'];
            Assert::numeric($maxTime);
            $debugStats['max_execution_time'] = max($maxTime, $executionTime);

            $pattern      = $this->normalizeQuery($queryArray->sql);
            $isRepetitive = $queryPatterns[$pattern]['count'] >= 3;

            if ($executionTime >= $this->missingIndexAnalyzerConfig->slowQueryThreshold) {
                $slowQueries = $debugStats['slow_queries'];
                Assert::integer($slowQueries);
                $debugStats['slow_queries'] = $slowQueries + 1;
                $queriesToExplain[$pattern] = $queryArray;
            } elseif ($isRepetitive && !isset($queriesToExplain[$pattern])) {
                $repetitiveQueries = $debugStats['repetitive_queries'];
                Assert::integer($repetitiveQueries);
                $debugStats['repetitive_queries'] = $repetitiveQueries + 1;
                $queriesToExplain[$pattern] = $queryArray;
            }
        }

        $debugStats['queries_to_explain']       = count($queriesToExplain);
        $debugStats['explain_results']          = [];
        $debugStats['should_suggest_decisions'] = [];

        return $queriesToExplain;
    }

    /**
     * Analyze selected queries and yield issues.
     * @param array<string, QueryData> $queriesToExplain
     * @param array<string, int|float|array<mixed>> $debugStats
     * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyzeSelectedQueries(array $queriesToExplain, array &$debugStats): \Generator
    {
        $explainCount = 0;

        foreach ($queriesToExplain as $pattern => $queryData) {
            if ($explainCount >= $this->missingIndexAnalyzerConfig->maxExplainQueries) {
                break;
            }

            try {
                yield from $this->analyzeQueryWithExplain($pattern, $queryData, $debugStats);
                ++$explainCount;
            } catch (\Throwable $e) {
                $this->recordExplainError($debugStats, $pattern, $e);
            }
        }
    }

    /**
     * Analyze a single query with EXPLAIN.
     * @param array<string, int|float|array<mixed>> $debugStats
     * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyzeQueryWithExplain(string $pattern, QueryData $queryData, array &$debugStats): \Generator
    {
        $attempts = $debugStats['explain_attempts'];
        Assert::integer($attempts);
        $debugStats['explain_attempts'] = $attempts + 1;

        $explain = $this->executeExplain($queryData);

        if ([] !== $explain) {
            $success = $debugStats['explain_success'];
            Assert::integer($success);
            $debugStats['explain_success'] = $success + 1;
            $this->recordExplainResult($debugStats, $pattern, $explain);
        }

        yield from $this->processExplainRows($explain, $queryData, $debugStats);
    }

    /**
     * Process EXPLAIN rows and yield issues.
     * @param array<mixed> $explain
     * @param array<string, int|float|array<mixed>> $debugStats
     * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function processExplainRows(array $explain, QueryData $queryData, array &$debugStats): \Generator
    {
        foreach ($explain as $row) {
            Assert::isArray($row);
            $shouldSuggest = $this->shouldSuggestIndex($row);

            $this->recordSuggestionDecision($debugStats, $row, $shouldSuggest);

            if ($shouldSuggest) {
                $suggestions = $debugStats['index_suggestions'];
                Assert::integer($suggestions);
                $debugStats['index_suggestions'] = $suggestions + 1;
                yield $this->createMissingIndexIssue($row, $queryData);
            } elseif ($this->isIndexFilteringPoorly($row)) {
                yield $this->createInefficientIndexIssue($row, $queryData);
            }
        }
    }

    /**
     * An index is used but the WHERE throws most of its rows away. MySQL and MariaDB give the
     * share of rows kept in "filtered"; the other platforms do not, and are left out.
     *
     * @param array<mixed> $row
     */
    private function isIndexFilteringPoorly(array $row): bool
    {
        $type = strtolower((string) ($row['type'] ?? ''));
        $filtered = $row['filtered'] ?? null;

        if (!in_array($type, ['ref', 'range', 'index_merge'], true) || empty($row['key']) || !is_numeric($filtered)) {
            return false;
        }

        return (int) ($row['rows'] ?? 0) >= $this->missingIndexAnalyzerConfig->minRowsScanned
            && (float) $filtered <= $this->missingIndexAnalyzerConfig->inefficientIndexMaxFilteredPercent;
    }

    /**
     * @param array<mixed> $row
     */
    private function createInefficientIndexIssue(array $row, QueryData $queryData): PerformanceIssue
    {
        $alias = (string) $row['table'];
        $tableInfo = $this->extractTableNameWithAlias($queryData->sql, $alias);
        $indexName = (string) $row['key'];
        $rows = (int) ($row['rows'] ?? 0);
        $filtered = rtrim(rtrim(number_format((float) $row['filtered'], 2, '.', ''), '0'), '.');
        $columns = $this->extractColumnsFromQuery($queryData->sql, $alias);

        $issueData = new IssueData(
            type: IssueType::INEFFICIENT_INDEX_USE->value,
            title: sprintf('Index %s on %s keeps %s%% of the rows it reads', $indexName, $tableInfo['realName'], $filtered),
            description: sprintf(
                'The index <code>%s</code> finds about %d rows in <code>%s</code>, then the WHERE discards all but %s%% of them. '
                . 'An index that also covers the filtered columns would read only the matching rows.',
                htmlspecialchars((string) $indexName, ENT_NOQUOTES),
                $rows,
                htmlspecialchars((string) $tableInfo['realName'], ENT_NOQUOTES),
                $filtered,
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                'Performance/inefficient_index_use',
                [
                    'table'      => $tableInfo['realName'],
                    'index_name' => $indexName,
                    'columns'    => $columns,
                    'rows'       => $rows,
                    'filtered'   => $filtered,
                ],
                new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::warning(),
                    title: sprintf('Cover the filtered columns of %s in one index', $tableInfo['realName']),
                    tags: ['performance', 'index', 'database'],
                ),
            ),
            queries: [$queryData],
            backtrace: $queryData->backtrace,
        );

        return new PerformanceIssue($issueData->toArray());
    }

    private function createMissingIndexIssue(array $row, QueryData $queryData): MissingIndexIssue
    {
        return new MissingIndexIssue([
            'table'        => $row['table'],
            'query'        => $queryData->sql,
            'rows_scanned' => $row['rows'] ?? 0,
            'suggestion'   => $this->suggestIndex($queryData->sql, $row),
            'severity'     => $this->calculateSeverity($row),
            'backtrace'    => $queryData->backtrace,
            'queries'      => [$queryData->toArray()],
        ]);
    }

    /**
     * Record EXPLAIN result for debugging.
     * @param array<string, int|float|array<mixed>> $debugStats
     * @param array<mixed> $explain
     */
    private function recordExplainResult(array &$debugStats, string $pattern, array $explain): void
    {
        $explainResults = $debugStats['explain_results'] ?? [];
        Assert::isArray($explainResults);

        if (count($explainResults) < 3) {
            /** @var array<mixed> $explainResultsTyped */
            $explainResultsTyped   = $explainResults;
            $explainResultsTyped[] = [
                'pattern' => substr($pattern, 0, 100),
                'explain' => $explain,
            ];
            $debugStats['explain_results'] = $explainResultsTyped;
        }
    }

    /**
     * Record suggestion decision for debugging.
     * @param array<string, int|float|array<mixed>> $debugStats
     * @param array<mixed> $row
     */
    private function recordSuggestionDecision(array &$debugStats, array $row, bool $shouldSuggest): void
    {
        $decisions = $debugStats['should_suggest_decisions'] ?? [];
        Assert::isArray($decisions);

        if (count($decisions) < 5) {
            /** @var array<mixed> $decisionsTyped */
            $decisionsTyped   = $decisions;
            $decisionsTyped[] = [
                'table'              => $row['table'] ?? 'N/A',
                'type'               => $row['type'] ?? 'N/A',
                'key'                => $row['key'] ?? 'NULL',
                'rows'               => $row['rows'] ?? 0,
                'should_suggest'     => $shouldSuggest,
                'min_rows_threshold' => $this->missingIndexAnalyzerConfig->minRowsScanned,
            ];
            $debugStats['should_suggest_decisions'] = $decisionsTyped;
        }
    }

    /**
     * Record EXPLAIN error for debugging.
     * @param array<string, int|float|array<mixed>> $debugStats
     */
    private function recordExplainError(array &$debugStats, string $pattern, \Throwable $throwable): void
    {
        $errors = $debugStats['explain_errors'] ?? [];
        Assert::isArray($errors);

        /** @var array<mixed> $errorsTyped */
        $errorsTyped   = $errors;
        $errorsTyped[] = [
            'pattern' => substr($pattern, 0, 100),
            'error'   => $throwable->getMessage(),
        ];
        $debugStats['explain_errors'] = $errorsTyped;
    }

    /**
     * Finalize and log debug statistics.
     * @param array<string, int|float|bool|array<mixed>> $debugStats
     */
    private function finalizeDebugStats(array $debugStats): void
    {
        $debugStats['threshold_ms']     = $this->missingIndexAnalyzerConfig->slowQueryThreshold;
        $debugStats['min_rows_scanned'] = $this->missingIndexAnalyzerConfig->minRowsScanned;
        $debugStats['explain_enabled']  = $this->missingIndexAnalyzerConfig->enabled;

        if (isset($debugStats['explain_errors']) && is_array($debugStats['explain_errors']) && count($debugStats['explain_errors']) > 0) {
            $this->logger?->error('MissingIndexAnalyzer encountered EXPLAIN errors', [
                'explain_errors' => $debugStats['explain_errors'],
                'total_queries' => $debugStats['total_queries'],
                'explain_attempts' => $debugStats['explain_attempts'],
                'explain_success' => $debugStats['explain_success'],
            ]);
        }

        $this->logger?->debug('MissingIndexAnalyzer Stats', $debugStats);
    }

    private function executeExplain(QueryData $queryData): array
    {
        $sql    = $queryData->sql;
        $params = $queryData->params;

        if (1 !== preg_match('/^\s*SELECT/i', $sql)) {
            return [];
        }

        if (is_object($params) && method_exists($params, 'getValue')) {
            $params = $params->getValue(true);
        }

        if (!is_array($params)) {
            $params = [];
        }

        try {
            $detector = $this->databasePlatformDetector ?? new DatabasePlatformDetector($this->connection);

            $explainQuery = $detector->getExplainQuery($sql);

            $result = $this->connection->executeQuery(
                $explainQuery,
                $params,
            );

            $rows = $detector->fetchAllAssociative($result);

            return $this->normalizeExplainOutput($rows, $detector);
        } catch (\Exception $exception) {
            CaughtExceptions::record($exception);
            return [];
        }
    }

    /**
     * Normalize EXPLAIN output between MySQL, PostgreSQL, and SQLite.
     */
    private function normalizeExplainOutput(array $rows, DatabasePlatformDetector $databasePlatformDetector): array
    {
        if ($databasePlatformDetector->isPostgreSQL()) {
            return $this->normalizePostgreSQLPlan(array_values(array_map(
                static fn (array $row): string => is_string($row['QUERY PLAN'] ?? null) ? $row['QUERY PLAN'] : '',
                $rows,
            )));
        }

        if ($databasePlatformDetector->isSQLite()) {
            return array_map(function (array $row): array {
                $detail = $row['detail'] ?? '';
                $table  = $this->extractTableFromSQLitePlan($detail);

                return [
                    'table'         => $table,
                    'type'          => $this->extractTypeFromSQLitePlan($detail),
                    'key'           => $this->extractKeyFromSQLitePlan($detail),
                    'rows'          => $this->extractRowsFromSQLitePlan($detail, $table),
                    'possible_keys' => null,
                    'Extra'         => $detail,
                ];
            }, $rows);
        }

        return $rows;
    }

    /**
     * Turn PostgreSQL's text plan into MySQL-like rows. Each plan node becomes a
     * row; its "Filter:" and "Index Cond:" lines are appended to Extra. The index
     * used goes into key: a bitmap heap scan takes it from its bitmap index scan
     * child. A sequential scan whose filter starts an existing index gets that
     * index as possible_keys: PostgreSQL chose the scan over it (low selectivity).
     * @param list<string> $lines
     * @return list<array<string, mixed>>
     */
    private function normalizePostgreSQLPlan(array $lines): array
    {
        $nodes = [];

        foreach ($lines as $line) {
            if (1 === preg_match('/\(cost=/', $line)) {
                $nodes[] = ['plan' => $line, 'details' => ''];
            } elseif ([] !== $nodes) {
                $nodes[array_key_last($nodes)]['details'] .= ' ' . trim($line);
            }
        }

        $rows = [];

        foreach ($nodes as $position => $node) {
            $plan  = $node['plan'];
            $type  = $this->extractTypeFromPostgreSQLPlan($plan);
            $table = str_contains($plan, 'Bitmap Index Scan') ? null : $this->extractTableFromPostgreSQLPlan($plan);
            $key   = $this->extractKeyFromPostgreSQLPlan($plan);

            if (null === $key && str_contains($plan, 'Bitmap Heap Scan')) {
                $key = $this->findBitmapIndexKey(array_slice($nodes, $position + 1));
            }

            $rows[] = [
                'table'         => $table,
                'type'          => $type,
                'key'           => $key,
                'rows'          => $this->extractRowsFromPostgreSQLPlan($plan),
                'possible_keys' => 'ALL' === $type && null !== $table ? $this->findIndexesServingFilter($table, $node['details']) : null,
                'Extra'         => trim($plan . $node['details']),
            ];
        }

        return $rows;
    }

    private function extractKeyFromPostgreSQLPlan(string $plan): ?string
    {
        if (1 === preg_match('/(?:Index(?: Only)? Scan(?: Backward)? using|Bitmap Index Scan on)\s+"?(\w+)/i', $plan, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @param list<array<'details'|'plan', string>> $childNodes
     */
    private function findBitmapIndexKey(array $childNodes): ?string
    {
        foreach ($childNodes as $childNode) {
            if (str_contains($childNode['plan'], 'Bitmap Index Scan')) {
                return $this->extractKeyFromPostgreSQLPlan($childNode['plan']);
            }
        }

        return null;
    }

    /**
     * Candidates for simple comparisons on an index's bare leading column.
     * Expressions and partial indexes need proof of applicability, so are not inferred here.
     */
    private function findIndexesServingFilter(string $table, string $details): ?string
    {
        if (1 !== preg_match('/Filter:(.*)/', $details, $matches)) {
            return null;
        }

        $servingIndexes = [];
        // Remove values before matching identifiers or Boolean operators.
        $filter = preg_replace("/'(?:''|[^'])*'/", "''", $matches[1]) ?? '';
        if (1 === preg_match('/\bOR\b/i', $filter)) {
            return null;
        }

        foreach ($this->getTableIndexes($table) as $index) {
            if ($index->hasOption('where')) {
                continue;
            }

            $leadingColumn = $this->leadingColumn($index);

            if (null !== $leadingColumn && 1 === preg_match('/(?:^|\bAND\b)\s*\(*\s*"?' . preg_quote($leadingColumn, '/') . '"?\s*(?:=|<=|>=|<(?!>)|>)\s*/i', $filter)) {
                $servingIndexes[] = $this->indexName($index);
            }
        }

        return [] === $servingIndexes ? null : implode(',', $servingIndexes);
    }

    /**
     * @return list<Index>
     */
    private function getTableIndexes(string $table): array
    {
        if (!isset($this->tableIndexesCache[$table])) {
            try {
                $this->tableIndexesCache[$table] = array_values($this->connection->createSchemaManager()->listTableIndexes($table));
            } catch (\Throwable $exception) {
                CaughtExceptions::record($exception);
                $this->tableIndexesCache[$table] = [];
            }
        }

        return $this->tableIndexesCache[$table];
    }

    /**
     * DBAL 4 deprecates Index::getColumns() in favour of getIndexedColumns().
     */
    private function leadingColumn(Index $index): ?string
    {
        if (method_exists($index, 'getIndexedColumns')) {
            $indexedColumns = $index->getIndexedColumns();

            return [] === $indexedColumns ? null : $indexedColumns[0]->getColumnName()->getIdentifier()->getValue();
        }

        return $index->getColumns()[0];
    }

    /**
     * DBAL 4 deprecates Index::getName() in favour of getObjectName().
     */
    private function indexName(Index $index): string
    {
        if (method_exists($index, 'getObjectName')) {
            /** @phpstan-ignore method.internalClass */
            return $index->getObjectName()->getIdentifier()->getValue();
        }

        return $index->getName(); // @phpstan-ignore method.internalClass
    }

    private function extractTableFromPostgreSQLPlan(string $plan): ?string
    {
        if (1 === preg_match('/\s+on\s+(\w+)/i', $plan, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function extractTypeFromPostgreSQLPlan(string $plan): string
    {
        if (false !== stripos($plan, 'Seq Scan')) {
            return 'ALL'; // Sequential scan = full table scan
        }

        if (false !== stripos($plan, 'Index Scan')) {
            return 'ref'; // Index scan
        }

        if (false !== stripos($plan, 'Index Only Scan')) {
            return 'index'; // Covering index
        }

        if (false !== stripos($plan, 'Bitmap')) {
            return 'range'; // Bitmap scan ~ range scan
        }

        return 'unknown';
    }

    private function extractRowsFromPostgreSQLPlan(string $plan): int
    {
        if (1 === preg_match('/rows=(\d+)/i', $plan, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function extractTableFromSQLitePlan(string $detail): ?string
    {
        if (1 === preg_match('/(?:SCAN|SEARCH)\s+(\w+)/i', $detail, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function extractTypeFromSQLitePlan(string $detail): string
    {
        if (false !== stripos($detail, 'SCAN ')) {
            return 'ALL'; // SCAN = full table scan
        }

        if (false !== stripos($detail, 'SEARCH') && false !== stripos($detail, 'USING INDEX')) {
            return 'ref'; // SEARCH with index
        }

        if (false !== stripos($detail, 'SEARCH')) {
            return 'ALL'; // SEARCH without index
        }

        return 'unknown';
    }

    private function extractKeyFromSQLitePlan(string $detail): ?string
    {
        if (1 === preg_match('/USING INDEX\s+(\w+)/i', $detail, $matches)) {
            return $matches[1];
        }

        return null; // No index used
    }

    private function extractRowsFromSQLitePlan(string $detail, ?string $table): int
    {
        if (false === stripos($detail, 'SCAN ')) {
            return 0;
        }

        if (null === $table) {
            return 0;
        }

        if (isset($this->sqliteRowCountCache[$table])) {
            return $this->sqliteRowCountCache[$table];
        }

        try {
            $quoted = $this->connection->getDatabasePlatform()->quoteSingleIdentifier($table);
            $count  = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $quoted));
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            $count = 0;
        }

        $this->sqliteRowCountCache[$table] = $count;

        return $count;
    }

    private function shouldSuggestIndex(array $explainRow): bool
    {
        $table        = $explainRow['table'] ?? null;
        $key          = $explainRow['key'] ?? null;
        $rows         = (int) ($explainRow['rows'] ?? 0);
        $possibleKeys = $explainRow['possible_keys'] ?? null;

        if (null === $table) {
            return false;
        }

        // An index is used, or exists and the optimizer judged a scan cheaper
        // (low selectivity): creating the same index again changes nothing.
        if (null !== $key || null !== $possibleKeys) {
            return false;
        }

        return $rows >= $this->missingIndexAnalyzerConfig->minRowsScanned;
    }

    private function calculateSeverity(array $explainRow): Severity
    {
        $rows = $explainRow['rows'] ?? 0;
        $type = strtoupper($explainRow['type'] ?? '');

        if ('ALL' === $type && $rows > 10000) {
            return Severity::CRITICAL;
        }

        if ($rows > 5000) {
            return Severity::CRITICAL;
        }

        return Severity::WARNING;
    }

    private function suggestIndex(string $sql, array $explainRow): ?SuggestionInterface
    {
        if (($explainRow['table'] ?? null) === null) {
            return null;
        }

        $tableAlias    = $explainRow['table'];
        $tableInfo     = $this->extractTableNameWithAlias($sql, $tableAlias);
        $realTableName = $tableInfo['realName'];
        $tableDisplay  = $tableInfo['display'];

        $columns = $this->extractColumnsFromQuery($sql, $explainRow['table']);

        if ([] === $columns) {
            return $this->suggestionFactory->createFromTemplate(
                'missing_index_generic',
                [
                    'table_display'   => $tableDisplay,
                    'real_table_name' => $realTableName,
                    'query'           => $sql,
                    'rows_scanned'    => $explainRow['rows'] ?? 0,
                ],
                new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::critical(),
                    title: sprintf('Missing Index on %s', $tableDisplay),
                    tags: ['performance', 'index', 'database'],
                ),
            );
        }

        $columnsList = implode(', ', $columns);
        $indexName   = 'IDX_' . strtoupper((string) $realTableName) . '_' . strtoupper(implode('_', $columns));

        return $this->suggestionFactory->createFromTemplate(
            'missing_index',
            [
                'table_display'   => $tableDisplay,
                'real_table_name' => $realTableName,
                'columns_list'    => $columnsList,
                'index_name'      => $indexName,
            ],
            new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::critical(),
                title: sprintf('Missing Index on %s', $tableDisplay),
                tags: ['performance', 'index', 'database'],
            ),
        );
    }

    private function normalizeQuery(string $sql): string
    {
        return SqlNormalizationCache::normalize($sql);
    }

    /**
     * Extracts the real table name from SQL query given its alias
     * Returns array with 'realName' and 'display' (format: "table_name alias").
     * @return array{realName: string, display: string}
     */
    private function extractTableNameWithAlias(string $sql, string $alias): array
    {
        $pattern = '/(?:FROM|JOIN)\s+([`\w]+)\s+(?:AS\s+)?' . preg_quote($alias, '/') . '\b/i';

        if (1 === preg_match($pattern, $sql, $matches)) {
            $realTableName = trim($matches[1], '`');

            return [
                'realName' => $realTableName,
                'display'  => $realTableName . ' ' . $alias,
            ];
        }

        return [
            'realName' => $alias,
            'display'  => $alias,
        ];
    }

    /**
     * Extract columns from query that could benefit from indexing.
     * Delegates to QueryColumnExtractor helper.
     * @return array<string>
     */
    private function extractColumnsFromQuery(string $sql, string $targetTable): array
    {
        return $this->queryColumnExtractor->extractColumns($sql, $targetTable);
    }
}
