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
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CollectionJoinDetector;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\InverseOneToOneLoad;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\MappingHelper;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\Mapping\ClassMetadata;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Webmozart\Assert\Assert;

class CartesianProductAnalyzer implements AnalyzerInterface
{
    private const int DEFAULT_N1_COLLECTION_THRESHOLD = 3;

    public function __construct(
        private readonly IssueFactoryInterface $issueFactory,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly SqlStructureExtractor $sqlExtractor,
        private readonly CollectionJoinDetector $collectionJoinDetector,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $n1CollectionThreshold = self::DEFAULT_N1_COLLECTION_THRESHOLD,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            function () use ($queryDataCollection) {
                $metadataMap = $this->collectionJoinDetector->buildMetadataMap();
                $seenKeys = [];

                $this->logger->debug('[CartesianProduct] metadataMap tables: ' . implode(', ', array_keys($metadataMap)));

                foreach ($queryDataCollection as $queryData) {
                    if (!$queryData->isSelect()) {
                        continue;
                    }

                    if (!$this->sqlExtractor->hasJoin($queryData->sql)) {
                        $this->logger->debug('[CartesianProduct] SKIP no join: ' . substr($queryData->sql, 0, 120));
                        continue;
                    }

                    $joins = $this->sqlExtractor->extractJoins($queryData->sql);

                    if ([] === $joins) {
                        $this->logger->debug('[CartesianProduct] SKIP extractJoins empty: ' . substr($queryData->sql, 0, 120));
                        continue;
                    }

                    $this->logger->debug('[CartesianProduct] Query has ' . count($joins) . ' joins: ' . substr($queryData->sql, 0, 200));
                    foreach ($joins as $j) {
                        $this->logger->debug('[CartesianProduct]   join: type=' . ($j['type'] ?? '?') . ' table=' . ($j['table'] ?? '?'));
                    }

                    $collectionTables = $this->findCollectionJoinTables($queryData->sql, $joins, $metadataMap);

                    $this->logger->debug('[CartesianProduct] collectionTables: [' . implode(', ', $collectionTables) . ']');

                    if (count($collectionTables) < 2) {
                        $this->logger->debug('[CartesianProduct] SKIP < 2 collection tables');
                        continue;
                    }

                    $sorted = $collectionTables;
                    sort($sorted);
                    $key = implode(',', $sorted);

                    if (isset($seenKeys[$key])) {
                        continue;
                    }

                    $seenKeys[$key] = true;
                    yield $this->createIssue($queryData, $collectionTables, $metadataMap);
                }

                yield from $this->detectCollectionN1Risk($queryDataCollection);
            },
        );
    }

    public function getName(): string
    {
        return 'Cartesian Product Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects cartesian product from multiple collection JOINs causing O(n^m) hydration complexity';
    }

    /**
     * @param array<mixed> $joins
     * @param array<string, \Doctrine\ORM\Mapping\ClassMetadata> $metadataMap
     * @return array<string>
     */
    private function findCollectionJoinTables(string $sql, array $joins, array $metadataMap): array
    {
        $selectClause = $this->sqlExtractor->extractSelectClause($sql) ?? '';
        $candidateJoins = array_filter(
            $joins,
            fn (array $join): bool => 'LEFT' === $join['type'] || $this->isFetchJoin($join, $selectClause),
        );

        $this->logger->debug('[CartesianProduct] findCollectionJoinTables: ' . count($candidateJoins) . ' candidate joins out of ' . count($joins) . ' total');

        if (count($candidateJoins) < 2) {
            $this->logger->debug('[CartesianProduct] SKIP < 2 candidate joins');
            return [];
        }

        $fromTable = $this->collectionJoinDetector->extractFromTable($sql, $metadataMap);

        if (null === $fromTable) {
            $this->logger->debug('[CartesianProduct] SKIP fromTable is null');
            return [];
        }

        $this->logger->debug('[CartesianProduct] fromTable: ' . $fromTable);

        $collections = [];

        foreach ($candidateJoins as $join) {
            Assert::isArray($join, 'Join must be an array');

            $isCollection = $this->collectionJoinDetector->isCollectionJoin($join, $metadataMap, $sql, $fromTable);
            $this->logger->debug('[CartesianProduct] ' . ($join['type'] ?? '?') . ' JOIN ' . ($join['table'] ?? '?') . ' isCollection=' . ($isCollection ? 'true' : 'false'));

            if ($isCollection) {
                $collections[$join['alias'] ?? $join['table']] = $join['table'];
            }
        }

        return $this->independentCollections($sql, $joins, $collections);
    }

    /**
     * The collections that multiply each other: two of them where neither hangs below the other. A chain
     * (user → posts → comments) returns each comment once, its rows add up and are not a product.
     *
     * @param array<mixed> $joins
     * @param array<string, string> $collections table by alias
     * @return list<string>
     */
    private function independentCollections(string $sql, array $joins, array $collections): array
    {
        $parents = [];
        foreach ($joins as $join) {
            $alias = $join['alias'] ?? $join['table'];
            $onClause = '/\bJOIN\s+' . preg_quote((string) $join['table'], '/') . '(?:\s+(?:AS\s+)?' . preg_quote((string) $alias, '/') . ')?\s+ON\s+(.*?)(?=\s+(?:(?:LEFT|RIGHT|INNER|CROSS|FULL)(?:\s+OUTER)?\s+)?JOIN\b|\s+WHERE\b|\s+GROUP\s+BY\b|\s+ORDER\s+BY\b|\s+LIMIT\b|$)/is';
            if (1 === preg_match($onClause, $sql, $match) && 1 === preg_match('/\b(?!' . preg_quote((string) $alias, '/') . '\.)(\w+)\./', $match[1], $parent)) {
                $parents[$alias] = $parent[1];
            }
        }
        $ancestors = static function (string $alias) use ($parents): array {
            $seen = [];
            while (isset($parents[$alias]) && !isset($seen[$parents[$alias]])) {
                $alias = $seen[$parents[$alias]] = $parents[$alias];
            }

            return array_keys($seen);
        };

        $independent = [];
        foreach (array_keys($collections) as $a) {
            foreach (array_keys($collections) as $b) {
                if ($a !== $b && !\in_array($a, $ancestors($b), true) && !\in_array($b, $ancestors($a), true)) {
                    $independent[$a] = $collections[$a];
                }
            }
        }

        return array_values($independent);
    }

    /**
     * An INNER JOIN whose columns are selected is a fetch join: its rows multiply the result like a LEFT JOIN.
     * One that only filters is left out, its rows are not hydrated.
     *
     * @param array<mixed> $join
     */
    private function isFetchJoin(array $join, string $selectClause): bool
    {
        $alias = $join['alias'] ?? null;

        if (!is_string($alias) || '' === $alias) {
            return false;
        }

        return 1 === preg_match('/(?<![\w.])' . preg_quote($alias, '/') . '\./', $selectClause);
    }

    /**
     * @param array<string> $tables
     * @param array<string, ClassMetadata<object>> $metadataMap
     */
    private function createIssue(QueryData $queryData, array $tables, array $metadataMap = []): IssueInterface
    {
        $joinCount = count($tables);
        $sql = $this->truncateQuery($queryData->sql);
        $joins = $this->collectionJoinDetector->joinSources($queryData->sql, array_values($tables));
        // The associations (organisationsVacation, organisationsWatch) say more than two "Organisation" tables.
        $relations = array_filter(array_map(static fn (array $join): mixed => $join['parent'], $joins), is_string(...));
        $named = count($relations) === $joinCount ? $relations : $tables;

        $issueData = new IssueData(
            type: IssueType::CARTESIAN_PRODUCT->value,
            title: sprintf('Cartesian Product: %d collection JOINs in one query', $joinCount),
            description: sprintf(
                'The query joins %d collections (%s), so the database returns one row for every combination of their rows. '
                . 'Row count and hydration cost grow with the product of the collection sizes, not their sum.',
                $joinCount,
                implode(', ', array_map(DescriptionHighlighter::code(...), $named)),
            ),
            severity: Severity::critical(),
            suggestion: $this->createSuggestion($joinCount, $tables, $sql, $this->rootRelations($queryData->sql, $tables, $metadataMap)),
            queries: [$queryData],
            backtrace: $queryData->backtrace,
            joins: $joins,
        );

        return $this->issueFactory->create($issueData);
    }

    /**
     * The entity the query starts from, and the association of that entity behind each joined table,
     * so the suggested code uses names that exist in the application.
     *
     * @param array<string> $tables
     * @param array<string, ClassMetadata<object>> $metadataMap
     * @return array{entity: ?string, relations: list<?string>}
     */
    private function rootRelations(string $sql, array $tables, array $metadataMap): array
    {
        $fromTable = [] === $metadataMap ? null : $this->collectionJoinDetector->extractFromTable($sql, $metadataMap);
        $root = null === $fromTable ? null : $metadataMap[$fromTable];

        $relations = [];
        foreach ($tables as $table) {
            $relations[] = null === $root ? null : $this->collectionFieldTo($root, $table, $metadataMap);
        }

        return ['entity' => $root?->getName(), 'relations' => $relations];
    }

    /**
     * @param ClassMetadata<object> $root
     * @param array<string, ClassMetadata<object>> $metadataMap
     */
    private function collectionFieldTo(ClassMetadata $root, string $table, array $metadataMap): ?string
    {
        foreach ($root->getAssociationNames() as $field) {
            if (!$root->isCollectionValuedAssociation($field)) {
                continue;
            }

            $target = $root->getAssociationTargetClass($field);
            foreach ($metadataMap as $tableName => $metadata) {
                if ($metadata->getName() === $target && 0 === strcasecmp($tableName, $table)) {
                    return $field;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string> $tables
     * @param array{entity: ?string, relations: list<?string>} $root
     */
    private function createSuggestion(int $joinCount, array $tables, string $sql, array $root = ['entity' => null, 'relations' => []]): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/multi_step_hydration',
            context: [
                'join_count' => $joinCount,
                'tables'     => $tables,
                'sql'        => $sql,
                'entity'     => $root['entity'],
                'relations'  => $root['relations'],
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::critical(),
                title: sprintf('Multi-Step Hydration for %d Collection JOINs (O(n^%d) complexity)', $joinCount, $joinCount),
                tags: ['performance', 'hydration', 'cartesian-product', 'join', 'optimization'],
            ),
        );
    }

    /**
     * Short name of the entity a foreign key column of $metadata points to.
     * @param ClassMetadata<object>|null $metadata
     */
    /**
     * @param ClassMetadata<object>|null $metadata
     */
    private function parentEntity(?ClassMetadata $metadata, string $foreignKey): ?string
    {
        $field = $this->foreignKeyAssociation($metadata, $foreignKey);

        if (null === $metadata || null === $field) {
            return null;
        }

        $target = $metadata->getAssociationTargetClass($field);

        return substr($target, (int) strrpos('\\' . $target, '\\'));
    }

    /**
     * The association of $metadata whose join column is $foreignKey.
     *
     * @param ClassMetadata<object>|null $metadata
     */
    private function foreignKeyAssociation(?ClassMetadata $metadata, string $foreignKey): ?string
    {
        if (null === $metadata) {
            return null;
        }

        $column = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $foreignKey));
        $column = str_ends_with($column, '_id') ? $column : $column . '_id';
        foreach ($metadata->getAssociationNames() as $field) {
            if ($metadata->isAssociationWithSingleJoinColumn($field) && strtolower($metadata->getSingleAssociationJoinColumnName($field)) === $column) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return \Generator<IssueInterface>
     */
    private function detectCollectionN1Risk(QueryDataCollection $queryDataCollection): \Generator
    {
        /** @var array<string, array<string, list<QueryData>>> $sourceGroups */
        $sourceGroups = [];
        $metadataMap = $this->collectionJoinDetector->buildMetadataMap();

        foreach ($queryDataCollection as $queryData) {
            if (!$queryData->isSelect() || InverseOneToOneLoad::inBacktrace($queryData->backtrace)) {
                continue;
            }

            $pattern = $this->sqlExtractor->detectNPlusOnePattern($queryData->sql)
                ?? $this->sqlExtractor->detectNPlusOneFromJoin($queryData->sql);

            // A single-row fetch (findOneBy in a loop) loads no collection: nothing to multiply.
            if (null === $pattern || 1 === preg_match('/\bLIMIT\s+1\b(?!\s*,)/i', $queryData->sql)) {
                continue;
            }

            $collectionTable = $pattern['table'];
            $metadata = $metadataMap[$collectionTable] ?? null;
            $field = $this->foreignKeyAssociation($metadata, $pattern['foreignKey']);

            if (null !== $metadata && null !== $field && ClassMetadata::ONE_TO_ONE === MappingHelper::getAssociationType($metadata->getAssociationMapping($field))) {
                continue;
            }

            // translatable_id on two tables means two different parents: group by the entity the key points to.
            // Without mapping, the key name is all there is.
            $sourceEntity = $this->parentEntity($metadata, $pattern['foreignKey']) ?? $pattern['foreignKey'];

            $sourceGroups[$sourceEntity][$collectionTable][] = $queryData;
        }

        foreach ($sourceGroups as $sourceEntity => $collections) {
            $qualifiedCollections = array_filter(
                $collections,
                fn (array $queries) => count($queries) >= $this->n1CollectionThreshold,
            );

            if (count($qualifiedCollections) < 2) {
                continue;
            }

            $tables = array_keys($qualifiedCollections);
            sort($tables);

            $this->logger->debug(sprintf(
                '[CartesianProduct] N+1 risk: %d collections on "%s": %s',
                count($tables),
                $sourceEntity,
                implode(', ', $tables),
            ));

            $sampleQueries = array_map(
                fn (array $queries) => $queries[0],
                $qualifiedCollections,
            );

            yield $this->createRiskIssue($sourceEntity, $tables, array_values($sampleQueries));
        }
    }

    /**
     * @param array<string> $tables
     * @param array<QueryData> $sampleQueries
     */
    private function createRiskIssue(string $sourceEntity, array $tables, array $sampleQueries): IssueInterface
    {
        $collectionCount = count($tables);

        $issueData = new IssueData(
            type: IssueType::CARTESIAN_PRODUCT_RISK->value,
            title: sprintf('Cartesian Product Risk: %d Collections on %s', $collectionCount, $sourceEntity),
            description: sprintf(
                '%d collections (%s) of entity <code>%s</code> are each lazy-loaded in a loop. '
                . 'Fetch-joining them all in one query to fix the N+1 would return the product of their rows.',
                $collectionCount,
                implode(', ', array_map(DescriptionHighlighter::code(...), $tables)),
                htmlspecialchars($sourceEntity, ENT_NOQUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->createRiskSuggestion($collectionCount, $tables, $sourceEntity),
            queries: $sampleQueries,
            backtrace: $sampleQueries[0]->backtrace ?? null,
        );

        return $this->issueFactory->create($issueData);
    }

    /**
     * @param array<string> $tables
     */
    private function createRiskSuggestion(int $collectionCount, array $tables, string $sourceEntity): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/multi_step_hydration',
            context: [
                'join_count' => $collectionCount,
                'tables'     => $tables,
                'sql'        => sprintf('N+1 collections on %s: %s', $sourceEntity, implode(', ', $tables)),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::warning(),
                title: sprintf(
                    'Multi-Step Hydration for %d Collections on %s (prevent O(n^%d) cartesian product)',
                    $collectionCount,
                    $sourceEntity,
                    $collectionCount,
                ),
                tags: ['performance', 'hydration', 'cartesian-product', 'n-plus-one', 'prevention'],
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
