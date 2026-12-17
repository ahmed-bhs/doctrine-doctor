<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Service;

use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Issue\DeduplicatableIssueInterface;
use AhmedBhs\DoctrineDoctor\Issue\FindingLocator;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;

/**
 * Deduplicates issues to avoid showing the same problem multiple times.
 * Rules:
 * - If N+1 detected, suppress "Frequent Query" and "Lazy Loading" for same query pattern
 * - If Missing Index detected, suppress less severe issues on same table
 * - Merge similar issues into one with higher severity
 * - Suppress low-impact issues that add noise
 */
final readonly class IssueDeduplicator
{
    private const array TYPES_NOT_GROUPED_BY_SQL = [
        IssueType::UNUSED_EAGER_LOAD->value,
        IssueType::LEFT_JOIN_WITH_NOT_NULL->value,
        IssueType::AGGREGATION_WITH_INNER_JOIN->value,
        IssueType::INTEGRITY_INCORRECT_NULL_COMPARISON->value,
        IssueType::TRANSACTION_UNCLOSED->value,
        IssueType::MISSING_VERSION_FIELD_FOR_CONCURRENCY->value,
        'division_by_zero',
    ];

    private FindingLocator $findingLocator;

    public function __construct()
    {
        $this->findingLocator = new FindingLocator();
    }

    /**
     * Remove duplicate and redundant issues.
     */
    public function deduplicate(IssueCollection $issues): IssueCollection
    {
        // Step 1: Group issues by query signature or entity/table
        $groupedIssues = $this->groupIssues($issues);

        // Step 2: Apply deduplication rules within each group
        $deduplicatedIssues = [];
        foreach ($groupedIssues as $group) {
            $result = $this->selectBestIssueWithDuplicates($group);
            if (null !== $result) {
                $deduplicatedIssues[] = $result;
            }
        }

        return IssueCollection::fromArray($deduplicatedIssues);
    }

    /**
     * Group issues by their root cause (query, table, entity).
     * @return array<string, IssueInterface[]>
     */
    private function groupIssues(IssueCollection $issues): array
    {
        $groups = [];

        foreach ($issues as $issue) {
            $signature = $this->getIssueSignature($issue);

            $groups[$signature] ??= [];

            $groups[$signature][] = $issue;
        }

        return $groups;
    }

    /**
     * Generate a signature for grouping related issues.
     * Issues with the same signature are candidates for deduplication.
     */
    private function getIssueSignature(IssueInterface $issue): string
    {
        $type = $issue->getType();
        $title = $issue->getTitle();
        $description = $issue->getDescription();
        $sql = $this->extractSqlFromIssue($issue);
        $entityOrTable = $this->extractEntityOrTable($title, $description, $sql);

        // Special handling: Issues that should NEVER be grouped together
        // even if they have the same SQL (they identify different problems)
        if (str_contains($title, 'Multiple Collection JOINs')) {
            return 'multi_collection_joins:' . md5($sql);
        }

        if (str_contains($title, 'Suboptimal LEFT JOIN')) {
            return 'suboptimal_left_join:' . md5($sql . ':' . ($entityOrTable ?? ''));
        }

        // Self-contained diagnoses identified by a stable issue type: they
        // describe an independent problem and must never be merged into another
        // issue that happens to touch the same SQL.
        $selfContainedTypes = [
            IssueType::DTO_HYDRATION->value,
            // A LIMIT that cuts a fetch-joined collection returns wrong results: never hide it behind a
            // performance finding on the same query.
            IssueType::SET_MAX_RESULTS_WITH_COLLECTION_JOIN->value,
            IssueType::FILTERED_FETCH_JOIN->value,
            // A cursor that skips or repeats rows at page boundaries returns wrong pages, whatever the speed.
            IssueType::CURSOR_PAGINATION_WITHOUT_TIEBREAKER->value,
            // Loaded entities left stale by a bulk write hold wrong values, however the write performs.
            IssueType::BULK_WRITE_ON_LOADED_ENTITIES->value,
            // A leading wildcard is its own cause, distinct from a function wrapping the same column.
            'ineffective_like_pattern',
            // Causes of a slow query: they say what to change, the slow query finding only that it is slow.
            IssueType::INEFFICIENT_INDEX_USE->value,
            IssueType::OR_ACROSS_JOINED_TABLES->value,
            // A collection rewritten at flush: its INSERTs must not be folded into a bulk insert finding.
            IssueType::COLLECTION_DELETE_REINSERT->value,
            // A write on every row of a table is never hidden behind another finding on the same SQL.
            IssueType::WRITE_WITHOUT_WHERE->value,
            // A list that can make the statement fail is its own cause, distinct from a slow query on the same SQL.
            IssueType::LARGE_IN_LIST->value,
        ];

        if (in_array($type, $selfContainedTypes, true)) {
            return $type . ':' . md5($sql);
        }

        $signature = $this->getEntityTypeSignature($type, $title, $description, $entityOrTable, $this->findingLocator->subjectOf($issue));
        if (null !== $signature) {
            return $signature;
        }

        // Mapping findings carry no SQL: two of them are the same finding only when they say the same
        // thing about the same class and field. A coarser key kept one of N, chosen by the metadata
        // load order, which differs between machines.
        if ('' === $sql) {
            $subject = $this->findingLocator->subjectOf($issue);
            if ('' !== $subject) {
                return 'subject:' . md5($type . ':' . $title . ':' . $subject . ':' . $description);
            }
        }

        // Try specific signature strategies in order of priority
        $signature = $this->getRepeatedQuerySignature($title, $entityOrTable);
        if (null !== $signature) {
            return $signature;
        }

        $signature = $this->getTableRelatedSignature($type, $title, $entityOrTable);
        if (null !== $signature) {
            return $signature;
        }

        $signature = $this->getSqlBasedSignature($sql);
        if (null !== $signature) {
            return $signature;
        }

        // Default: use title + entity as signature. Metadata analyzers reuse one
        // title for every mapped field they flag, so the field is part of the
        // signature too: otherwise each field after the first would be hidden.
        $field = $issue->getData()['field'] ?? null;

        return 'generic:' . md5($title . ':' . ($entityOrTable ?? '') . (is_string($field) ? '::' . $field : ''));
    }

    /**
     * Group noisy field-level integrity issues by entity + type.
     * Example: User::$orders, User::$sessions, User::$socialAccounts -> one "collection_uninitialized" issue for User.
     */
    private function getEntityTypeSignature(
        string $type,
        string $title,
        string $description,
        ?string $entityOrTable,
        string $subject = '',
    ): ?string {
        $entityScopedTypes = [
            'collection_uninitialized',
            'float_for_money',
            'float_in_money_embeddable',
            'property_type_mismatch',
            'type_hint_mismatch',
            'entity_manager_in_entity',
        ];

        if (!in_array($type, $entityScopedTypes, true)) {
            return null;
        }

        // The class named in the issue data first, then the one in the title ("X::$field"), and only then a word
        // read from the prose, which can be anything ("on every flush" gave "every").
        $entity = $this->subjectClass($subject);

        if (null === $entity && 1 === preg_match('/\b([A-Z][A-Za-z0-9_]*)::\\?\$/', $title, $matches)) {
            $entity = $matches[1];
        }

        if (null === $entity && 1 === preg_match('/\b([A-Z][A-Za-z0-9_]*)::\$/', $description, $matches)) {
            $entity = $matches[1];
        }

        $entity ??= $entityOrTable;

        if (null === $entity) {
            return null;
        }

        $normalizedEntity = str_replace('_', '', strtolower($entity));

        return "entity_type:{$type}:{$normalizedEntity}";
    }

    /**
     * Short class name of a "Fully\\Qualified\\Class::$field" subject, or null.
     */
    private function subjectClass(string $subject): ?string
    {
        $class = explode('::', $subject)[0];
        if ('' === $class) {
            return null;
        }

        $position = strrpos($class, '\\');

        return false === $position ? $class : substr($class, $position + 1);
    }

    /**
     * Extract SQL from issue's queries array.
     * Supports both QueryData objects and legacy array format.
     */
    private function extractSqlFromIssue(IssueInterface $issue): string
    {
        // Grouped by title and table: their SQL would fold them into a "Too Many JOINs" on the same query, which
        // outranks them and would hide a critical finding.
        if (\in_array($issue->getType(), self::TYPES_NOT_GROUPED_BY_SQL, true)) {
            return '';
        }

        $queries = $issue->getQueries();

        if (0 === count($queries)) {
            return '';
        }

        $firstQuery = $queries[0];

        // Handle object with public sql property (QueryData or similar)
        if (is_object($firstQuery) && property_exists($firstQuery, 'sql')) {
            /** @var object{sql: string} $firstQuery */
            return $firstQuery->sql;
        }

        // Handle array format
        if (is_array($firstQuery) && isset($firstQuery['sql'])) {
            assert(is_string($firstQuery['sql']), 'SQL must be a string');
            return $firstQuery['sql'];
        }

        return '';
    }

    /**
     * Get signature for repeated query issues (N+1, Lazy Loading, Frequent Query).
     */
    private function getRepeatedQuerySignature(string $title, ?string $entityOrTable): ?string
    {
        // Match patterns like:
        // - "N+1 Query Detected: 35 queries"
        // - "Frequent Query Executed 35 Times"
        // - "Lazy Loading in Loop: 35 queries"
        // - "Doctrine 2LC Opportunity (35 fast entity loads)"
        if (1 !== preg_match('/(\d+)\s+(?:[a-z]+\s+){0,2}(?:queries?|executions?|times?|rows?|loads?)\b/i', $title, $matches)) {
            return null;
        }

        if (null === $entityOrTable) {
            return null;
        }

        // Normalize entity/table name to lowercase and remove underscores for consistent grouping
        // Examples: "BillLine" -> "billline", "bill_line" -> "billline"
        $normalizedEntity = str_replace('_', '', strtolower($entityOrTable));

        return "repeated_query:{$normalizedEntity}:{$matches[1]}";
    }

    /**
     * Get signature for table-related issues (Index, ORDER BY, findAll).
     */
    private function getTableRelatedSignature(string $type, string $title, ?string $entityOrTable): ?string
    {
        if (null === $entityOrTable) {
            return null;
        }

        // Normalize entity/table name to lowercase and remove underscores for consistent grouping
        $normalizedEntity = str_replace('_', '', strtolower($entityOrTable));

        // Issue types that describe the same table-level indexing problem and are
        // therefore safe to collapse together. Matching on the type rather than on
        // the title keeps unrelated analyzers out of the group: several of them
        // legitimately mention "index" while diagnosing something else entirely.
        $tablePerformanceTypes = [
            IssueType::MISSING_INDEX->value,
        ];

        if (in_array($type, $tablePerformanceTypes, true)) {
            return "table_performance:{$normalizedEntity}";
        }

        $tableQueryTypes = [
            IssueType::FIND_ALL->value,
        ];

        if (in_array($type, $tableQueryTypes, true)) {
            return "table_query:{$normalizedEntity}";
        }

        // Legacy fallback: issues created before the typed constants were applied
        // still carry a generic type, so the title remains the only signal. Kept
        // deliberately narrow — it only applies when the type is not itself a
        // recognised IssueType, which is what stops unrelated typed issues from
        // being pulled into the group.
        if (null !== IssueType::tryFrom($type)) {
            return null;
        }

        if (str_contains($title, 'Index') || str_contains($title, 'index')) {
            return "table_performance:{$normalizedEntity}";
        }

        if (str_contains($title, 'ORDER BY') || str_contains($title, 'findAll')) {
            return "table_query:{$normalizedEntity}";
        }

        return null;
    }

    /**
     * Get signature based on SQL query normalization.
     */
    private function getSqlBasedSignature(string $sql): ?string
    {
        if ('' === $sql) {
            return null;
        }

        $normalizedSql = $this->normalizeSql($sql);

        return 'sql:' . md5($normalizedSql);
    }

    /**
     * Extract entity or table name from issue information.
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function extractEntityOrTable(string $title, string $description, string $sql): ?string
    {
        // Try entity name first (e.g., "BillLine", "SubscriptionLine")
        if (1 === preg_match('/\b(?i:entity|class)\s+["\']?([A-Z]\w+)["\']?/', $title, $matches)) {
            return $matches[1];
        }

        // A name in the description may be a code chip: "entity <code>User</code>".
        if (1 === preg_match('/\b(?i:entity|class)\s+(?:<code>)?["\']?([A-Z]\w+)["\']?/', $description, $matches)) {
            return $matches[1];
        }

        // Try table name in title (e.g., "table 'categories'", "on categories")
        if (1 === preg_match('/\b(?:table|FROM|JOIN|on)\s+["\']?(\w+)["\']?/i', $title, $matches)
            && !in_array(strtolower($matches[1]), ['table', 'from', 'join', 'on', 'static'], true)) {
            return $matches[1];
        }

        // Extract from SQL - try to get the main table
        if ('' !== $sql) {
            // Try FROM clause first
            if (1 === preg_match('/FROM\s+(\w+)/i', $sql, $matches)) {
                return $matches[1];
            }

            // Try WHERE clause for table reference (e.g., "WHERE T0.ID = ?")
            if (1 === preg_match('/WHERE\s+T\d+\.ID\s*=.*?FROM\s+(\w+)/is', $sql, $matches)) {
                return $matches[1];
            }
        }

        // Last resort: a table named in the description. Prose such as "benefit from
        // Doctrine" matches too, which is why the SQL is read first.
        if (1 === preg_match('/\b(?:table|FROM|JOIN|on)\s+(?:<code>)?["\']?(\w+)["\']?/i', $description, $matches)
            && !in_array(strtolower($matches[1]), ['table', 'from', 'join', 'on', 'static'], true)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Normalize SQL query for comparison.
     */
    private function normalizeSql(string $sql): string
    {
        // Remove parameters and literals
        $normalized = preg_replace('/\?|\d+|\'[^\']*\'/i', '?', $sql);
        $normalized ??= $sql;

        // Normalize whitespace
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        if (null === $normalized) {
            return strtolower(trim($sql));
        }

        // Convert to lowercase
        return strtolower(trim($normalized));
    }

    /**
     * Select the best issue to keep from a group of similar issues and attach duplicates.
     * Priority order (highest to lowest):
     * 1. N+1 Query (root cause of performance issue)
     * 2. Missing Index (infrastructure issue)
     * 3. Lazy Loading (symptom of N+1)
     * 4. Slow Query (general performance)
     * 5. Frequent Query (may be intentional caching)
     * 6. Query Caching Opportunity (optimization suggestion)
     * @param IssueInterface[] $issues
     */
    private function selectBestIssueWithDuplicates(array $issues): ?IssueInterface
    {
        if (1 === count($issues)) {
            return $issues[0];
        }

        // Define priority weights for different issue types
        $priorities = [
            'N+1 Query' => 100,
            'Missing Index' => 90,
            'Multiple Collection JOINs' => 85,  // JoinOptimizationAnalyzer - multi-step hydration opportunity (O(n^m) complexity)
            'Lazy Loading' => 80,
            'Too Many JOINs' => 75,  // JoinOptimizationAnalyzer - technical SQL optimization
            'Suboptimal LEFT JOIN' => 73,  // JoinOptimizationAnalyzer - LEFT JOIN on NOT NULL should be INNER JOIN
            'Excessive Eager Loading' => 72,  // EagerLoadingAnalyzer - performance/cartesian product risk
            'Slow Query' => 70,
            'Unused JOIN' => 60,
            'Frequent Query' => 50,
            'Query Caching' => 40,
            'ORDER BY without LIMIT' => 30,
            'findAll()' => 20,
        ];

        $bestIssue = null;
        $bestPriority = -1;
        $bestSeverity = -1;
        $duplicates = [];

        foreach ($issues as $issue) {
            $title = $issue->getTitle();
            $severity = $this->getSeverityWeight($issue->getSeverity());

            // Find matching priority
            $priority = 0;

            foreach ($priorities as $keyword => $weight) {
                if (str_contains($title, $keyword)) {
                    $priority = $weight;
                    break;
                }
            }

            // Select issue with highest priority, then severity
            if ($priority > $bestPriority ||
                ($priority === $bestPriority && $severity > $bestSeverity)) {
                // Current best becomes a duplicate if it exists
                if (null !== $bestIssue) {
                    $duplicates[] = $bestIssue;
                }
                $bestPriority = $priority;
                $bestSeverity = $severity;
                $bestIssue = $issue;
            } else {
                // This issue is lower priority, mark it as duplicate
                $duplicates[] = $issue;
            }
        }

        // Attach duplicates to the best issue
        if (null !== $bestIssue && count($duplicates) > 0 && $bestIssue instanceof DeduplicatableIssueInterface) {
            $bestIssue->setDuplicatedIssues($duplicates);
        }

        return $bestIssue;
    }

    /**
     * Convert severity enum to numeric weight for comparison.
     */
    private function getSeverityWeight(Severity $severity): int
    {
        return match ($severity) {
            Severity::CRITICAL => 3,
            Severity::WARNING => 2,
            Severity::INFO => 1,
        };
    }
}
