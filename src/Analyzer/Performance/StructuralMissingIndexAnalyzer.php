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
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\MissingIndexIssue;
use AhmedBhs\DoctrineDoctor\Utils\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Detects missing indexes by comparing WHERE-equality columns against the
 * real schema, independent of row count or EXPLAIN output.
 *
 * Unlike MissingIndexAnalyzer (EXPLAIN-based, requires slow/repetitive
 * queries and enough rows to trigger), this analyzer flags every SELECT
 * whose leading WHERE-equality column has no index starting with it, even
 * on a table with a handful of rows. The issue is latent today and becomes
 * a real full table scan once the table grows.
 */
class StructuralMissingIndexAnalyzer implements AnalyzerInterface
{
    /** @var array<string, list<Index>> */
    private array $tableIndexesCache = [];

    /** @var array<string, array<string, true>> */
    private array $booleanColumnsCache = [];

    /** @var array<string, array<string, true>>|null boolean columns of each mapped table, read once from the mapping */
    private ?array $mappedBooleanColumns = null;

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly Connection $connection,
        private readonly SqlStructureExtractor $sqlStructureExtractor = new SqlStructureExtractor(),
        private readonly ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seenPatterns = [];

                foreach ($queryDataCollection->onlySelects() as $queryData) {
                    $pattern = $this->sqlStructureExtractor->normalizeQuery($queryData->sql);

                    if (isset($seenPatterns[$pattern])) {
                        continue;
                    }

                    $seenPatterns[$pattern] = true;

                    yield from $this->analyzeQuery($queryData);
                }
            },
        );
    }

    /**
     * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyzeQuery(QueryData $queryData): \Generator
    {
        foreach ($this->extractEqualityColumnsByTable($queryData->sql) as $tableName => $columns) {
            $indexes = $this->getTableIndexes($tableName);

            if ([] === $indexes && !$this->tableExists($tableName)) {
                continue;
            }

            $booleanColumns = $this->getBooleanColumns($tableName);

            foreach ($columns as $column) {
                // Two values: the optimizer scans the table rather than use such an index.
                if (isset($booleanColumns[$column]) || $this->isLeadingColumnOfAnyIndex($column, $indexes)) {
                    continue;
                }

                yield $this->createIssue($tableName, $column, $queryData);
            }
        }
    }

    /**
     * Each WHERE-equality column under the table its qualifier points to: a filter on a
     * joined table is checked against that table, not against the FROM table.
     *
     * @return array<string, list<string>>
     */
    private function extractEqualityColumnsByTable(string $sql): array
    {
        $tables = $this->sqlStructureExtractor->extractAllTables($sql);
        $tablesByQualifier = [];

        foreach ($tables as $table) {
            $tablesByQualifier[strtolower($table['table'])] = $table['table'];

            if (null !== $table['alias'] && '' !== $table['alias']) {
                $tablesByQualifier[strtolower($table['alias'])] = $table['table'];
            }
        }

        // An unqualified column belongs to the only table, and is ambiguous once there are joins.
        $unqualifiedTable = 1 === count($tables) ? $tables[0]['table'] : null;

        $columnsByTable = [];

        foreach ($this->sqlStructureExtractor->extractWhereConditions($sql) as $condition) {
            if ('=' !== $condition['operator']) {
                continue;
            }

            $tableName = null === $condition['alias']
                ? $unqualifiedTable
                : ($tablesByQualifier[strtolower($condition['alias'])] ?? null);

            if (null === $tableName || '' === $tableName) {
                continue;
            }

            $columnsByTable[$tableName][strtolower($condition['column'])] = true;
        }

        return array_map(array_keys(...), $columnsByTable);
    }

    /**
     * @return array<string, true>
     */
    private function getBooleanColumns(string $tableName): array
    {
        if (isset($this->booleanColumnsCache[$tableName])) {
            return $this->booleanColumnsCache[$tableName];
        }

        // Reading the columns from the database costs a few ms per table on each request, the mapping already knows them.
        $mapped = $this->mappedBooleanColumns();

        if (isset($mapped[strtolower($tableName)])) {
            return $this->booleanColumnsCache[$tableName] = $mapped[strtolower($tableName)];
        }

        $booleanColumns = [];

        try {
            foreach ($this->connection->createSchemaManager()->listTableColumns($tableName) as $name => $column) {
                if ($column->getType() instanceof BooleanType) {
                    $booleanColumns[strtolower((string) $name)] = true;
                }
            }
        } catch (DbalException $exception) {
            CaughtExceptions::record($exception);
            // Unknown columns: nothing is skipped.
        }

        return $this->booleanColumnsCache[$tableName] = $booleanColumns;
    }

    /**
     * @return array<string, array<string, true>>
     */
    private function mappedBooleanColumns(): array
    {
        if (null !== $this->mappedBooleanColumns) {
            return $this->mappedBooleanColumns;
        }

        $this->mappedBooleanColumns = [];

        if (null === $this->entityManager) {
            return $this->mappedBooleanColumns;
        }

        try {
            $allMetadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        } catch (\Throwable $throwable) {
            CaughtExceptions::record($throwable);

            return $this->mappedBooleanColumns;
        }

        foreach ($allMetadata as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                continue;
            }

            // Single table inheritance: every class of the hierarchy adds its columns to the same table.
            $table = strtolower($metadata->getTableName());
            $this->mappedBooleanColumns[$table] ??= [];

            foreach ($metadata->getFieldNames() as $fieldName) {
                if ('boolean' === $metadata->getTypeOfField($fieldName)) {
                    $this->mappedBooleanColumns[$table][strtolower($metadata->getColumnName($fieldName))] = true;
                }
            }
        }

        return $this->mappedBooleanColumns;
    }

    /**
     * @return list<Index>
     */
    private function getTableIndexes(string $tableName): array
    {
        if (isset($this->tableIndexesCache[$tableName])) {
            return $this->tableIndexesCache[$tableName];
        }

        try {
            $schemaManager = $this->connection->createSchemaManager();
            $indexes = array_values($schemaManager->listTableIndexes($tableName));
        } catch (DbalException $exception) {
            CaughtExceptions::record($exception);
            $indexes = [];
        }

        $this->tableIndexesCache[$tableName] = $indexes;

        return $indexes;
    }

    private function tableExists(string $tableName): bool
    {
        try {
            return $this->connection->createSchemaManager()->tablesExist([$tableName]);
        } catch (DbalException $exception) {
            CaughtExceptions::record($exception);
            return false;
        }
    }

    /**
     * @param list<Index> $indexes
     */
    private function isLeadingColumnOfAnyIndex(string $column, array $indexes): bool
    {
        foreach ($indexes as $index) {
            // The primary key is an index too: its leading column is covered here.
            $leadingColumn = $this->leadingColumn($index);

            if (null !== $leadingColumn && strtolower($leadingColumn) === $column) {
                return true;
            }
        }

        return false;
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

    private function createIssue(string $tableName, string $column, QueryData $queryData): MissingIndexIssue
    {
        $indexName = 'IDX_' . strtoupper($tableName) . '_' . strtoupper($column);

        return new MissingIndexIssue([
            'table' => $tableName,
            'query' => $queryData->sql,
            'rows_scanned' => 0,
            'severity' => Severity::info(),
            'backtrace' => $queryData->backtrace,
            'queries' => [$queryData->toArray()],
            'description' => sprintf(
                'A query on table <code>%s</code> filters by <code>%s</code>, which leads no index. It is cheap on a small table and becomes a full scan as the table grows.',
                htmlspecialchars($tableName, ENT_NOQUOTES),
                htmlspecialchars($column, ENT_NOQUOTES),
            ),
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                'missing_index',
                [
                    'table_display' => $tableName,
                    'real_table_name' => $tableName,
                    'columns_list' => $column,
                    'index_name' => $indexName,
                ],
                new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::info(),
                    title: sprintf('Missing Index on %s', $tableName),
                    tags: ['performance', 'index', 'database', 'structural'],
                ),
            ),
        ]);
    }
}
