<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlNormalizationCache;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Suggestion\StructuredSuggestion;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionContent;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionContentBlock;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Webmozart\Assert\Assert;

/**
 * Detects queries that load entire entities when only a few fields are needed.
 * Loading full entities when you only need 1-2 fields wastes:
 * - Memory (40-80% more than needed)
 * - Network bandwidth (50-90% more data transfer)
 * - Database resources (fetching unused columns)
 * Example:
 * BAD:
 *   SELECT u FROM User u  -- Loads ALL 20 fields
 *   Then uses only: $user->getUsername()
 *  GOOD:
 *   SELECT PARTIAL u.{id, username} FROM User u  -- Loads only 2 fields
 *   Or: SELECT u.id, u.username FROM User u  -- Array result
 */
class PartialObjectAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    /**
     * Minimum number of queries to trigger detection.
     */
    private const int MIN_QUERY_COUNT = 3;

    /**
     * Keywords that suggest write operations (exclude from detection).
     */
    private const array WRITE_PATTERNS = [
        'UPDATE',
        'DELETE',
        'INSERT',
        'SET',
    ];

    public function __construct(
        private readonly int $threshold = 5,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        //  Article pattern: Use generator instead of array
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                //  Convert to array locally to allow multiple iterations (count + grouping)
                $queriesArray = $queryDataCollection->toArray();

                if (count($queriesArray) < self::MIN_QUERY_COUNT) {
                    return; //  Generator: use empty return instead of returning value
                }

                // Group queries by their DQL pattern
                $queryPatterns = $this->groupQueriesByPattern(QueryDataCollection::fromArray($queriesArray));

                foreach ($queryPatterns as $pattern => $queryGroup) {
                    if (count($queryGroup) < $this->threshold) {
                        continue;
                    }

                    // Check if queries are loading full entities
                    // Use first query's original SQL (not normalized pattern) for detection
                    Assert::string($pattern, 'Pattern key must be string');
                    $firstQuery = $queryGroup[0];
                    $originalSql = $firstQuery->sql;

                    if ($this->isFullEntityLoad($originalSql)) {
                        $issue = $this->createPartialObjectIssue($queryGroup);
                        yield $issue;
                    }
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Partial Object Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects queries loading full entities when partial objects or array hydration would be more efficient';
    }

    /**
     * Group queries by their normalized pattern.
     */
    private function groupQueriesByPattern(QueryDataCollection $queryDataCollection): array
    {

        $patterns = [];

        foreach ($queryDataCollection as $query) {
            $sql = $query->sql;

            // Skip write operations
            if ($this->isWriteOperation($sql)) {
                continue;
            }

            // Normalize query to create pattern
            $pattern = $this->normalizeQuery($sql);

            $patterns[$pattern] ??= [];

            $patterns[$pattern][] = $query;
        }

        return $patterns;
    }

    /**
     * Check if query is a write operation.
     */
    private function isWriteOperation(string $sql): bool
    {
        $upperSql = strtoupper($sql);
        return array_any(self::WRITE_PATTERNS, fn ($pattern) => str_contains($upperSql, (string) $pattern));
    }

    /**
     * Normalizes query using universal SQL parser method with caching.
     *
     * Migration from regex to SQL Parser:
     * - Replaced 4 regex patterns with SqlStructureExtractor::normalizeQuery()
     * - More robust: properly parses SQL structure
     * - Handles complex queries, subqueries, joins
     * - Fallback to regex if parser fails
     * - OPTIMIZED: Uses global cache for 654x speedup
     */
    private function normalizeQuery(string $sql): string
    {
        return SqlNormalizationCache::normalize($sql);
    }

    /**
     * Check if query loads full entities (SELECT e FROM Entity e).
     */
    private function isFullEntityLoad(string $sql): bool
    {
        $upperSql = strtoupper($sql);

        if (1 === preg_match('/SELECT\s+([a-z]\w*)\s+FROM/i', $sql, $matches)) {
            $selectPart = $matches[1];

            if (!str_contains($selectPart, '.') && !str_contains($selectPart, ',')) {
                return true;
            }
        }

        return str_contains($upperSql, 'SELECT *');
    }

    /**
     * Create issue for partial object optimization opportunity.
     */
    private function createPartialObjectIssue(array $queries): PerformanceIssue
    {
        $count      = count($queries);
        $firstQuery = $queries[0];
        $example    = $firstQuery instanceof QueryData ? $firstQuery->sql : ($firstQuery['sql'] ?? '');

        // Extract entity name from query
        $entityName = $this->extractEntityName($example);

        // Calculate potential savings
        $avgTime          = $this->calculateAverageTime($queries);
        $estimatedSavings = $this->estimateSavings($avgTime, $count);

        $performanceIssue = new PerformanceIssue([
            'query_count'       => $count,
            'example_query'     => $example,
            'entity'            => $entityName,
            'avg_time'          => $avgTime,
            'estimated_savings' => $estimatedSavings,
            'queries'           => [$firstQuery],
        ]);

        $performanceIssue->setSeverity($count > 10 ? 'critical' : 'warning');
        $performanceIssue->setTitle(sprintf('Full Entity Loading: %d queries on %s', $count, $entityName));
        $performanceIssue->setMessage(
            sprintf('%d queries loading full entities of <code>%s</code> ran in this request. ', $count, htmlspecialchars($entityName, ENT_NOQUOTES)) .
            'Every column is fetched and hydrated, even when the page reads only a few fields.',
        );
        $performanceIssue->setSuggestion($this->buildSuggestion($entityName));

        return $performanceIssue;
    }

    /**
     * Extract entity name from DQL/SQL query.
     */
    private function extractEntityName(string $sql): string
    {
        // Try to extract from DQL: SELECT u FROM User u
        if (1 === preg_match('/FROM\s+([A-Z]\w+(?:\\[A-Z]\w+)*)/i', $sql, $matches)) {
            return $matches[1];
        }

        // Try to extract from SQL: SELECT * FROM users
        if (1 === preg_match('/FROM\s+([a-z_]+)/i', $sql, $matches)) {
            return $matches[1];
        }

        return 'Entity';
    }

    /**
     * Calculate average execution time.
     */
    private function calculateAverageTime(array $queries): float
    {
        $total = 0;
        $count = 0;

        foreach ($queries as $query) {
            if ($query instanceof QueryData) {
                $total += $query->executionTime->inMilliseconds();
                ++$count;
            } elseif (isset($query['executionMS'])) {
                $total += $query['executionMS'];
                ++$count;
            }
        }

        return $count > 0 ? round($total / $count, 2) : 0;
    }

    /**
     * Estimate potential memory/time savings.
     */
    private function estimateSavings(float $avgTime, int $count): string
    {
        // Conservative estimate: 40% memory savings, 20% time savings
        $memorySavings = 40;
        $timeSavings   = round($avgTime * 0.2 * $count, 2);

        return sprintf('%d%% memory reduction, ~%sms total time saved', $memorySavings, $timeSavings);
    }

    /**
     * Build detailed suggestion.
     */
    private function buildSuggestion(string $entityName): StructuredSuggestion
    {
        $class = $this->entityClass($entityName);
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);

        $blocks = [
            SuggestionContentBlock::code(
                "// Before: every column of every row, for one field\n" .
                "\$entities = \$em->createQuery('SELECT e FROM {$class} e')->getResult();\n" .
                "foreach (\$entities as \$entity) {\n" .
                "    echo \$entity->getName();\n" .
                "}\n\n" .
                "// After: only the columns the page shows, in a read-only object\n" .
                "\$rows = \$em->createQuery(\n" .
                "    'SELECT NEW App\\Dto\\{$short}Row(e.id, e.name) FROM {$class} e'\n" .
                ')->getResult();',
                'php',
            ),
            SuggestionContentBlock::text('Other ways to read less:'),
            SuggestionContentBlock::unorderedList([
                'A list or an export: `getArrayResult()` returns plain arrays.',
                'A single column: `getSingleColumnResult()` returns its values.',
                'Entity methods on a few fields: `SELECT PARTIAL e.{id, name}`. With native lazy objects (ORM 3.4+ on PHP 8.4), reading another field then costs one extra query per entity.',
            ]),
        ];

        return new StructuredSuggestion(
            title: 'Read only the columns the page uses',
            suggestionContent: new SuggestionContent($blocks),
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::PERFORMANCE,
                severity: Severity::WARNING,
                title: 'Read only the columns the page uses',
                tags: ['performance', 'memory', 'hydration'],
            ),
            summary: 'Loading full entities when you only need a few fields fetches and hydrates columns nobody reads. Use DTO, array or scalar hydration instead, or partial objects when entity methods are needed.',
        );
    }

    /**
     * A query of the profiler names a table: show it as the entity class a DQL query expects.
     */
    private function entityClass(string $name): string
    {
        if (str_contains($name, '\\') || 1 === preg_match('/^[A-Z][A-Za-z0-9]*$/', $name)) {
            return str_contains($name, '\\') ? $name : 'App\\Entity\\' . $name;
        }

        return 'App\\Entity\\' . str_replace('_', '', ucwords(strtolower($name), '_'));
    }
}
