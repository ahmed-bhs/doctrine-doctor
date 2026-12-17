<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Service;

use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Issue\DeduplicatableIssueInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Service\IssueDeduplicator;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueCategory;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\QueryExecutionTime;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for IssueDeduplicator.
 */
final class IssueDeduplicatorTest extends TestCase
{
    private IssueDeduplicator $deduplicator;

    protected function setUp(): void
    {
        $this->deduplicator = new IssueDeduplicator();
    }

    #[Test]
    public function it_removes_duplicate_n_plus_one_and_lazy_loading_issues(): void
    {
        // Arrange
        $queryData1 = new QueryData(
            sql: 'SELECT * FROM bill_line WHERE id = ?',
            executionTime: QueryExecutionTime::fromMilliseconds(50.0),
        );

        $nPlusOneIssue = $this->createIssue(
            'N+1 Query detected: 212 queries on BillLine',
            'N+1 Query pattern detected',
            Severity::CRITICAL,
            [$queryData1],
        );

        $lazyLoadingIssue = $this->createIssue(
            'Lazy Loading in Loop: 212 queries on BillLine',
            'Lazy loading detected in loop',
            Severity::WARNING,
            [$queryData1],
        );

        $frequentQueryIssue = $this->createIssue(
            'Frequent Query: 212 executions',
            'Query executed frequently',
            Severity::INFO,
            [$queryData1],
        );

        $issues = IssueCollection::fromArray([
            $nPlusOneIssue,
            $lazyLoadingIssue,
            $frequentQueryIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(1, $deduplicated, 'Should keep only the N+1 issue');
        self::assertSame('N+1 Query detected: 212 queries on BillLine', $deduplicated->toArray()[0]->getTitle());
    }

    #[Test]
    public function it_keeps_distinct_issues_unchanged(): void
    {
        // Arrange
        $queryData1 = new QueryData(
            sql: 'SELECT * FROM bill_line',
            executionTime: QueryExecutionTime::fromMilliseconds(50.0),
        );

        $queryData2 = new QueryData(
            sql: 'SELECT * FROM time_entry WHERE is_incorrect = 1',
            executionTime: QueryExecutionTime::fromMilliseconds(100.0),
        );

        $nPlusOneIssue = $this->createIssue(
            'N+1 Query detected: 212 queries on BillLine',
            'N+1 on BillLine',
            Severity::CRITICAL,
            [$queryData1],
        );

        $missingIndexIssue = $this->createIssue(
            'Missing Index on time_entry: 138547 rows scanned',
            'Missing index detected',
            Severity::CRITICAL,
            [$queryData2],
        );

        $issues = IssueCollection::fromArray([
            $nPlusOneIssue,
            $missingIndexIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(2, $deduplicated, 'Should keep both distinct issues');
    }

    #[Test]
    public function it_prioritizes_n_plus_one_over_frequent_query(): void
    {
        // Arrange
        $queryData = new QueryData(
            sql: 'SELECT * FROM subscription_line',
            executionTime: QueryExecutionTime::fromMilliseconds(30.0),
        );

        $frequentQueryIssue = $this->createIssue(
            'Frequent Query: 31 executions on SubscriptionLine',
            'Frequent query detected',
            Severity::WARNING,
            [$queryData],
        );

        $nPlusOneIssue = $this->createIssue(
            'N+1 Query detected: 31 queries on SubscriptionLine',
            'N+1 detected',
            Severity::CRITICAL,
            [$queryData],
        );

        $issues = IssueCollection::fromArray([
            $frequentQueryIssue, // Intentionally first to test prioritization
            $nPlusOneIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(1, $deduplicated);
        $keptIssue = $deduplicated->toArray()[0];
        self::assertStringContainsString('N+1 Query', $keptIssue->getTitle());
    }

    #[Test]
    public function it_keeps_orthogonal_aggregation_and_repeated_query_issues_on_same_sql(): void
    {
        $queryData = new QueryData(
            sql: 'SELECT id, COUNT(x) FROM history GROUP BY id',
            executionTime: QueryExecutionTime::fromMilliseconds(1.0),
        );

        $nPlusOneSqlIssue = new PerformanceIssue([
            'type' => IssueType::N_PLUS_ONE->value,
            'title' => 'N+1 SQL pattern (DBAL): 3 similar queries',
            'description' => 'The same SQL pattern was executed 3 times',
            'severity' => Severity::INFO->value,
            'queries' => [$queryData],
        ]);

        $dtoHydrationIssue = new PerformanceIssue([
            'type' => IssueType::DTO_HYDRATION->value,
            'title' => 'Aggregation Query Without DTO Hydration',
            'description' => 'Aggregation query that could use DTO hydration',
            'severity' => Severity::WARNING->value,
            'queries' => [$queryData],
        ]);

        $deduplicated = $this->deduplicator->deduplicate(IssueCollection::fromArray([
            $nPlusOneSqlIssue,
            $dtoHydrationIssue,
        ]));

        self::assertCount(2, $deduplicated, 'A repetition diagnosis and an aggregation/hydration diagnosis are orthogonal and must both survive');
    }

    #[Test]
    public function it_keeps_missing_index_and_slow_query_as_distinct_issues(): void
    {
        // Arrange - These are actually different issues (missing index vs slow execution)
        // so they should NOT be deduplicated
        $queryData = new QueryData(
            sql: 'SELECT * FROM time_entry WHERE is_incorrect = 1',
            executionTime: QueryExecutionTime::fromMilliseconds(45.0),
        );

        $slowQueryIssue = $this->createIssue(
            'Slow Query: 45ms',
            'Slow query detected',
            Severity::WARNING,
            [$queryData],
        );

        $missingIndexIssue = $this->createIssue(
            'Missing index on table time_entry: 138547 rows scanned',
            'Missing index detected',
            Severity::CRITICAL,
            [$queryData],
        );

        $issues = IssueCollection::fromArray([
            $slowQueryIssue,
            $missingIndexIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert - Both should be kept as they are distinct issue types
        self::assertCount(2, $deduplicated);
    }

    #[Test]
    public function it_handles_empty_collection(): void
    {
        // Arrange
        $issues = IssueCollection::fromArray([]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(0, $deduplicated);
    }

    #[Test]
    public function it_handles_single_issue(): void
    {
        // Arrange
        $issue = $this->createIssue(
            'N+1 Query detected',
            'Description',
            Severity::CRITICAL,
            [],
        );
        $issues = IssueCollection::fromArray([$issue]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(1, $deduplicated);
    }

    #[Test]
    public function it_prefers_higher_severity_when_same_priority(): void
    {
        // Arrange - Same issue type but different severity
        $queryData = new QueryData(
            sql: 'SELECT * FROM bill_line',
            executionTime: QueryExecutionTime::fromMilliseconds(50.0),
        );

        $criticalIssue = $this->createIssue(
            'N+1 Query detected: 212 queries',
            'Critical N+1',
            Severity::CRITICAL,
            [$queryData],
        );

        $warningIssue = $this->createIssue(
            'N+1 Query detected: 212 queries',
            'Warning N+1',
            Severity::WARNING,
            [$queryData],
        );

        $issues = IssueCollection::fromArray([
            $warningIssue, // Intentionally first
            $criticalIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(1, $deduplicated);
        $keptIssue = $deduplicated->toArray()[0];
        self::assertSame(Severity::CRITICAL, $keptIssue->getSeverity());
    }

    #[Test]
    public function it_keeps_distinct_issues_when_title_has_no_numeric_pattern(): void
    {
        $issue1 = $this->createIssue(
            'Potential query problem on BillLine',
            'Issue without numeric marker in title',
            Severity::CRITICAL,
            [new QueryData('SELECT * FROM bill_line WHERE id = ?', QueryExecutionTime::fromMilliseconds(40.0))],
        );

        $issue2 = $this->createIssue(
            'Potential query problem on BillLine (variant)',
            'Another issue without numeric marker in title',
            Severity::WARNING,
            [new QueryData('SELECT * FROM bill_line WHERE user_id = ?', QueryExecutionTime::fromMilliseconds(35.0))],
        );

        $deduplicated = $this->deduplicator->deduplicate(IssueCollection::fromArray([$issue1, $issue2]));

        // Contract: deduplicate() must not collapse unrelated issues by accident.
        self::assertCount(2, $deduplicated);
    }

    #[Test]
    public function it_handles_query_data_objects_instead_of_arrays(): void
    {
        // Arrange - This tests the actual runtime behavior where getQueries() returns QueryData objects
        $queryData1 = new QueryData(
            sql: 'SELECT * FROM bill_line WHERE id = ?',
            executionTime: QueryExecutionTime::fromMilliseconds(50.0),
        );

        $queryData2 = new QueryData(
            sql: 'SELECT * FROM subscription_line WHERE id = ?',
            executionTime: QueryExecutionTime::fromMilliseconds(30.0),
        );

        $nPlusOneIssue = $this->createIssue(
            'N+1 Query detected: 212 queries on BillLine',
            'N+1 Query pattern detected',
            Severity::CRITICAL,
            [$queryData1], // QueryData object, not array
        );

        $lazyLoadingIssue = $this->createIssue(
            'Lazy Loading in Loop: 212 queries on BillLine',
            'Lazy loading detected in loop',
            Severity::WARNING,
            [$queryData1], // Same QueryData object
        );

        $differentIssue = $this->createIssue(
            'N+1 Query detected: 31 queries on SubscriptionLine',
            'N+1 on different entity',
            Severity::CRITICAL,
            [$queryData2], // Different QueryData object
        );

        $issues = IssueCollection::fromArray([
            $nPlusOneIssue,
            $lazyLoadingIssue,
            $differentIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(2, $deduplicated, 'Should keep N+1 on BillLine and N+1 on SubscriptionLine');
        $titles = array_map(fn (IssueInterface $issue) => $issue->getTitle(), $deduplicated->toArray());
        self::assertContains('N+1 Query detected: 212 queries on BillLine', $titles);
        self::assertContains('N+1 Query detected: 31 queries on SubscriptionLine', $titles);
        self::assertNotContains('Lazy Loading in Loop: 212 queries on BillLine', $titles);
    }

    #[Test]
    public function it_tracks_duplicated_issues_in_best_issue(): void
    {
        // Arrange
        $queryData = new QueryData(
            sql: 'SELECT * FROM bill_line WHERE id = ?',
            executionTime: QueryExecutionTime::fromMilliseconds(50.0),
        );

        $nPlusOneIssue = $this->createIssue(
            'N+1 Query detected: 212 queries on BillLine',
            'N+1 Query pattern detected',
            Severity::CRITICAL,
            [$queryData],
        );

        $lazyLoadingIssue = $this->createIssue(
            'Lazy Loading in Loop: 212 queries on BillLine',
            'Lazy loading detected in loop',
            Severity::WARNING,
            [$queryData],
        );

        $frequentQueryIssue = $this->createIssue(
            'Frequent Query: 212 executions on BillLine',
            'Frequent query detected',
            Severity::INFO,
            [$queryData],
        );

        $issues = IssueCollection::fromArray([
            $nPlusOneIssue,
            $lazyLoadingIssue,
            $frequentQueryIssue,
        ]);

        // Act
        $deduplicated = $this->deduplicator->deduplicate($issues);

        // Assert
        self::assertCount(1, $deduplicated, 'Should keep only the N+1 issue');
        $bestIssue = $deduplicated->toArray()[0];
        self::assertSame('N+1 Query detected: 212 queries on BillLine', $bestIssue->getTitle());
        self::assertInstanceOf(DeduplicatableIssueInterface::class, $bestIssue);

        // Verify duplicated issues are tracked
        $duplicates = $bestIssue->getDuplicatedIssues();
        self::assertCount(2, $duplicates, 'Should track 2 duplicated issues');

        $duplicateTitles = array_map(fn (IssueInterface $issue) => $issue->getTitle(), $duplicates);
        self::assertContains('Lazy Loading in Loop: 212 queries on BillLine', $duplicateTitles);
        self::assertContains('Frequent Query: 212 executions on BillLine', $duplicateTitles);
    }

    #[Test]
    public function it_deduplicates_collection_uninitialized_issues_by_entity(): void
    {
        $issues = IssueCollection::fromArray([
            new IntegrityIssue([
                'type' => 'collection_uninitialized',
                'title' => 'Uninitialized Collection: User::$orders',
                'description' => 'Collection property User::$orders is not initialized.',
                'severity' => 'critical',
                'queries' => [],
            ]),
            new IntegrityIssue([
                'type' => 'collection_uninitialized',
                'title' => 'Uninitialized Collection: User::$socialAccounts',
                'description' => 'Collection property User::$socialAccounts is not initialized.',
                'severity' => 'critical',
                'queries' => [],
            ]),
            new IntegrityIssue([
                'type' => 'collection_uninitialized',
                'title' => 'Uninitialized Collection: User::$sessions',
                'description' => 'Collection property User::$sessions is not initialized.',
                'severity' => 'critical',
                'queries' => [],
            ]),
        ]);

        $deduplicated = $this->deduplicator->deduplicate($issues);

        self::assertCount(1, $deduplicated);
        $keptIssue = $deduplicated->toArray()[0];
        self::assertSame('collection_uninitialized', $keptIssue->getType());
        self::assertInstanceOf(DeduplicatableIssueInterface::class, $keptIssue);
        /** @var DeduplicatableIssueInterface $keptIssue */
        self::assertCount(2, $keptIssue->getDuplicatedIssues());
    }

    #[Test]
    public function it_keeps_two_index_issues_of_different_types_on_the_same_table(): void
    {
        $issues = IssueCollection::fromArray([
            new PerformanceIssue([
                'type' => IssueType::MISSING_INDEX->value,
                'title' => 'Missing Index on users.email',
                'description' => 'table users needs an index',
                'severity' => 'critical',
                'queries' => [],
            ]),
            new IntegrityIssue([
                'type' => IssueType::UNIQUE_ENTITY_WITHOUT_INDEX->value,
                'title' => 'Index missing for UniqueEntity',
                'description' => 'table users needs attention',
                'severity' => 'warning',
                'queries' => [],
            ]),
        ]);

        $deduplicated = $this->deduplicator->deduplicate($issues);

        self::assertCount(2, $deduplicated, 'Two distinct issue types must not be merged because both titles mention an index');
    }

    #[Test]
    public function it_keeps_the_config_file_and_runtime_proxy_issues_separate(): void
    {
        $issues = IssueCollection::fromArray([
            $this->createConfigurationIssue(
                'Proxy Auto-Generation Enabled in Production (config file)',
                'The production configuration file enables auto_generate_proxy_classes.',
            ),
            $this->createConfigurationIssue(
                'Proxy Auto-Generation Enabled in Production (runtime)',
                'The EntityManager reports auto_generate_proxy_classes as enabled.',
            ),
        ]);

        $deduplicated = $this->deduplicator->deduplicate($issues);

        self::assertCount(
            2,
            $deduplicated,
            'Each proxy analyzer covers a case the other cannot observe, so neither may hide the other',
        );
    }

    #[Test]
    public function it_merges_two_missing_index_issues_on_the_same_table(): void
    {
        $issues = IssueCollection::fromArray([
            new PerformanceIssue([
                'type' => IssueType::MISSING_INDEX->value,
                'title' => 'Missing Index on users.email',
                'description' => 'table users needs an index',
                'severity' => 'critical',
                'queries' => [],
            ]),
            new PerformanceIssue([
                'type' => IssueType::MISSING_INDEX->value,
                'title' => 'Missing Index on users.created_at',
                'description' => 'table users needs an index',
                'severity' => 'warning',
                'queries' => [],
            ]),
        ]);

        $deduplicated = $this->deduplicator->deduplicate($issues);

        self::assertCount(1, $deduplicated, 'Same type on the same table stays grouped');
    }

    #[Test]
    public function it_keeps_same_titled_issues_on_different_fields_of_the_same_entity(): void
    {
        $issues = IssueCollection::fromArray([
            new IntegrityIssue([
                'type' => IssueType::INTEGRITY_GENERIC->value,
                'title' => 'Dangerous cascade="all" Detected',
                'description' => 'Field customer in entity Order uses cascade="all".',
                'severity' => 'critical',
                'queries' => [],
                'entity' => 'App\Entity\Order',
                'field' => 'customer',
            ]),
            new IntegrityIssue([
                'type' => IssueType::INTEGRITY_GENERIC->value,
                'title' => 'Dangerous cascade="all" Detected',
                'description' => 'Field products in entity Order uses cascade="all".',
                'severity' => 'critical',
                'queries' => [],
                'entity' => 'App\Entity\Order',
                'field' => 'products',
            ]),
        ]);

        $deduplicated = $this->deduplicator->deduplicate($issues);

        self::assertCount(2, $deduplicated, 'Each mapped field carries its own fix, so neither may hide the other');
    }

    #[Test]
    public function it_merges_same_titled_issues_on_the_same_field(): void
    {
        $issue = static fn (): IntegrityIssue => new IntegrityIssue([
            'type' => IssueType::INTEGRITY_GENERIC->value,
            'title' => 'Dangerous cascade="all" Detected',
            'description' => 'Field customer in entity Order uses cascade="all".',
            'severity' => 'critical',
            'queries' => [],
            'entity' => 'App\Entity\Order',
            'field' => 'customer',
        ]);

        $deduplicated = $this->deduplicator->deduplicate(IssueCollection::fromArray([$issue(), $issue()]));

        self::assertCount(1, $deduplicated);
    }

    private function createConfigurationIssue(string $title, string $description): IntegrityIssue
    {
        return new IntegrityIssue([
            'type' => IssueType::CONFIGURATION->value,
            'title' => $title,
            'description' => $description,
            'severity' => 'critical',
            'queries' => [],
        ]);
    }

    /**
     * Create a mock issue for testing.
     *
     * @param array<int, QueryData> $queries
     */
    private function createIssue(
        string $title,
        string $description,
        Severity $severity,
        array $queries,
    ): IssueInterface {
        return new class($title, $description, $severity, $queries) implements DeduplicatableIssueInterface {
            private array $duplicatedIssues = [];

            public function __construct(
                private readonly string $title,
                private readonly string $description,
                private readonly Severity $severity,
                private readonly array $queries,
            ) {
            }

            public function getType(): string
            {
                return 'test_issue';
            }

            public function getTitle(): string
            {
                return $this->title;
            }

            public function getDescription(): string
            {
                return $this->description;
            }

            public function getSeverity(): Severity
            {
                return $this->severity;
            }

            public function getCategory(): IssueCategory
            {
                return IssueCategory::PERFORMANCE;
            }

            public function getSuggestion(): ?SuggestionInterface
            {
                return null;
            }

            public function getBacktrace(): ?array
            {
                return null;
            }

            public function getQueries(): array
            {
                return $this->queries;
            }

            public function getData(): array
            {
                return [];
            }

            public function toArray(): array
            {
                return [
                    'type' => $this->getType(),
                    'title' => $this->title,
                    'description' => $this->description,
                    'severity' => $this->severity->value,
                    'category' => $this->getCategory()->value,
                    'queries' => $this->queries,
                ];
            }

            public function getDuplicatedIssues(): array
            {
                return $this->duplicatedIssues;
            }

            public function addDuplicatedIssue(IssueInterface $issue): void
            {
                $this->duplicatedIssues[] = $issue;
            }

            public function setDuplicatedIssues(array $issues): void
            {
                $this->duplicatedIssues = $issues;
            }
        };
    }

    #[Test]
    public function it_keeps_the_same_mapping_finding_on_different_entities(): void
    {
        $issues = [];
        foreach (['App\\Entity\\Order', 'App\\Entity\\OrderItem', 'App\\Entity\\OrderItem'] as $entity) {
            $issues[] = new IntegrityIssue([
                'type' => 'integrity_generic',
                'title' => 'Bidirectional Association Inconsistency',
                'description' => sprintf('Field adjustments in %s has orphanRemoval=true, but the owning side is nullable.', $entity),
                'severity' => 'critical',
                'entity' => $entity,
                'field' => 'adjustments',
                'queries' => [],
            ]);
        }

        $deduplicated = $this->deduplicator->deduplicate(IssueCollection::fromArray($issues));

        self::assertCount(2, $deduplicated);
    }

    #[Test]
    public function it_never_merges_a_limit_on_a_collection_join_into_a_performance_finding(): void
    {
        $query = new QueryData(
            sql: 'SELECT p0_.id, v1_.id FROM product p0_ LEFT JOIN variant v1_ ON v1_.product_id = p0_.id LIMIT 24',
            executionTime: QueryExecutionTime::fromMilliseconds(40.0),
        );
        $issues = IssueCollection::fromArray([
            new PerformanceIssue(['type' => IssueType::CARTESIAN_PRODUCT->value, 'title' => 'Cartesian Product: 2 collection JOINs in one query', 'description' => 'Rows multiply.', 'severity' => 'critical', 'queries' => [$query]]),
            new PerformanceIssue(['type' => IssueType::SET_MAX_RESULTS_WITH_COLLECTION_JOIN->value, 'title' => 'setMaxResults() with Collection Join Detected', 'description' => 'LIMIT cuts the collection.', 'severity' => 'critical', 'queries' => [$query]]),
        ]);

        $titles = array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $this->deduplicator->deduplicate($issues)->toArray());

        self::assertContains('setMaxResults() with Collection Join Detected', $titles);
        self::assertCount(2, $titles);
    }

    #[Test]
    public function it_groups_type_mismatches_by_their_own_entity_not_by_a_word_of_the_description(): void
    {
        $issues = [];
        foreach (['ProductImage' => 'position', 'ProductTranslation' => 'locale', 'TaxonTranslation' => 'locale'] as $class => $field) {
            $issues[] = new IntegrityIssue([
                'type' => 'property_type_mismatch',
                'title' => sprintf('Type Mismatch: %s::$%s', $class, $field),
                'description' => sprintf('Property %s::$%s is typed ?string but the mapping expects string. Doctrine can see a change on every flush.', $class, $field),
                'severity' => 'warning',
                'entity' => 'App\\Entity\\' . $class,
                'field' => $field,
                'queries' => [],
            ]);
        }

        self::assertCount(3, $this->deduplicator->deduplicate(IssueCollection::fromArray($issues)));
    }

    #[Test]
    public function it_keeps_a_leading_wildcard_next_to_a_function_on_the_same_column(): void
    {
        $query = new QueryData(
            sql: "SELECT subject FROM audit_log WHERE LOWER(subject) LIKE '%1234%'",
            executionTime: QueryExecutionTime::fromMilliseconds(43.0),
        );
        $issues = IssueCollection::fromArray([
            new PerformanceIssue(['type' => 'function_on_predicate_column', 'title' => 'LOWER() Wraps Predicate Column subject', 'description' => 'No index.', 'severity' => 'warning', 'queries' => [$query]]),
            new PerformanceIssue(['type' => 'ineffective_like_pattern', 'title' => 'LIKE With Leading Wildcard', 'description' => 'No index.', 'severity' => 'warning', 'queries' => [$query]]),
        ]);

        self::assertCount(2, $this->deduplicator->deduplicate($issues));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function findingsOnASlowQuery(): iterable
    {
        yield 'index that keeps few of the rows it reads' => [IssueType::INEFFICIENT_INDEX_USE->value, 'Index IDX_ADMIN on audit_log keeps 10% of the rows it reads'];
        yield 'OR across joined tables' => [IssueType::OR_ACROSS_JOINED_TABLES->value, 'Ugly OR Across Joined Tables (product, product_variant)'];
        yield 'collection deleted and inserted again' => [IssueType::COLLECTION_DELETE_REINSERT->value, 'Collection Deleted and Reinserted: article_label (5 rows)'];
        yield 'large IN list' => [IssueType::LARGE_IN_LIST->value, 'Large IN List: 12000 Values on a0_.admin_id'];
        yield 'write without WHERE' => [IssueType::WRITE_WITHOUT_WHERE->value, 'DELETE Without WHERE: cart_item'];
        yield 'cursor on a column that does not identify a row' => [IssueType::CURSOR_PAGINATION_WITHOUT_TIEBREAKER->value, 'Cursor Pagination on Non-Unique Column audit_log.created_at'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('findingsOnASlowQuery')]
    public function it_never_hides_a_diagnosis_behind_the_slow_query_finding_on_the_same_sql(string $type, string $title): void
    {
        $query = new QueryData(
            sql: 'SELECT a0_.id FROM audit_log a0_ WHERE a0_.admin_id = ? AND a0_.action = ? ORDER BY a0_.created_at DESC LIMIT 50',
            executionTime: QueryExecutionTime::fromMilliseconds(439.0),
        );
        $issues = IssueCollection::fromArray([
            new PerformanceIssue(['type' => IssueType::SLOW_QUERY->value, 'title' => 'Slow Query: 439.00ms', 'description' => 'Slow.', 'severity' => 'critical', 'queries' => [$query]]),
            new PerformanceIssue(['type' => $type, 'title' => $title, 'description' => 'The cause.', 'severity' => 'warning', 'queries' => [$query]]),
        ]);

        $titles = array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $this->deduplicator->deduplicate($issues)->toArray());

        self::assertContains($title, $titles);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function findingsOnAQueryWithManyJoins(): iterable
    {
        yield 'collections fetch-joined together' => [IssueType::UNUSED_EAGER_LOAD->value, 'Over-Eager Loading: 3 collection JOINs in one query'];
        yield 'LEFT JOIN filtered by IS NOT NULL' => [IssueType::LEFT_JOIN_WITH_NOT_NULL->value, 'LEFT JOIN with IS NOT NULL Check'];
        yield 'aggregate over repeated rows' => [IssueType::AGGREGATION_WITH_INNER_JOIN->value, 'SUM with INNER JOIN May Cause Incorrect Results'];
        yield 'division by zero' => ['division_by_zero', 'Possible Division by Zero'];
        yield 'comparison with NULL' => [IssueType::INTEGRITY_INCORRECT_NULL_COMPARISON->value, 'Incorrect NULL Comparison'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('findingsOnAQueryWithManyJoins')]
    public function it_never_hides_a_diagnosis_behind_too_many_joins_on_the_same_sql(string $type, string $title): void
    {
        $query = new QueryData(
            sql: 'SELECT e0_.id FROM orders e0_ LEFT JOIN document d1_ ON d1_.order_id = e0_.id',
            executionTime: QueryExecutionTime::fromMilliseconds(4.0),
        );
        $issues = IssueCollection::fromArray([
            new PerformanceIssue(['type' => 'performance', 'title' => 'Too Many JOINs in Single Query (6 tables)', 'description' => 'Many.', 'severity' => 'warning', 'queries' => [$query]]),
            new PerformanceIssue(['type' => $type, 'title' => $title, 'description' => 'The cause.', 'severity' => 'critical', 'queries' => [$query]]),
        ]);

        $titles = array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $this->deduplicator->deduplicate($issues)->toArray());

        self::assertContains($title, $titles);
    }
}
