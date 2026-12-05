<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\MissingIndexAnalyzer;
use AhmedBhs\DoctrineDoctor\Analyzer\Performance\MissingIndexAnalyzerConfig;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An index can be used and still read many rows that the WHERE then throws away: MySQL and MariaDB
 * say so in the "filtered" column of EXPLAIN, the share of the rows read that the condition keeps.
 */
#[CoversClass(MissingIndexAnalyzer::class)]
final class MissingIndexAnalyzerInefficientIndexTest extends TestCase
{
    private const string SQL = "SELECT o0_.id FROM orders o0_ WHERE o0_.customer_id = 42 AND o0_.status = 'shipped'";

    // The profiler records durations in seconds.
    private const float SLOW_QUERY_SECONDS = 0.12;

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function explainRows(): iterable
    {
        yield 'index reads many rows, the filter keeps almost none' => [['type' => 'ref', 'rows' => 48225, 'filtered' => 0.03], 1];
        yield 'index range reads many rows, the filter keeps few' => [['type' => 'range', 'rows' => 20000, 'filtered' => 5.0], 1];
        yield 'index rows all kept' => [['type' => 'ref', 'rows' => 48225, 'filtered' => 100.0], 0];
        yield 'filter keeps a large share' => [['type' => 'ref', 'rows' => 48225, 'filtered' => 50.0], 0];
        yield 'few rows read' => [['type' => 'ref', 'rows' => 300, 'filtered' => 0.5], 0];
        yield 'unique lookup' => [['type' => 'eq_ref', 'rows' => 1, 'filtered' => 1.0], 0];
        yield 'filtered column missing' => [['type' => 'ref', 'rows' => 48225, 'filtered' => null], 0];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[Test]
    #[DataProvider('explainRows')]
    public function it_reports_an_index_whose_rows_are_mostly_discarded_by_the_filter(array $row, int $expectedIssues): void
    {
        $issues = $this->analyzeWithExplain($row);

        self::assertCount($expectedIssues, $issues);
        if (1 === $expectedIssues) {
            self::assertSame(IssueType::INEFFICIENT_INDEX_USE->value, $issues[0]->getType());
            self::assertSame('warning', $issues[0]->getSeverity()->value);
            self::assertStringContainsString('idx_customer', $issues[0]->getTitle());
        }
    }

    #[Test]
    public function its_suggestion_is_a_composite_index_starting_with_the_used_index_column(): void
    {
        $issues = $this->analyzeWithExplain(['type' => 'ref', 'rows' => 48225, 'filtered' => 0.03]);

        $suggestion = $issues[0]->getSuggestion();
        self::assertNotNull($suggestion);
        self::assertStringContainsString('customer_id, status', $suggestion->getCode());
    }

    #[Test]
    public function its_index_puts_the_filtered_columns_before_the_sort_column(): void
    {
        $sql = 'SELECT a0_.id FROM audit_log a0_ WHERE a0_.admin_id = 21 AND a0_.action = \'order.export\' ORDER BY a0_.createdAt DESC LIMIT 50';
        $issues = $this->analyzeWithExplain(['table' => 'a0_', 'key' => 'idx_admin', 'possible_keys' => 'idx_admin', 'rows' => 99543, 'filtered' => 10.0, 'Extra' => 'Using where; Using filesort'], sql: $sql);

        $suggestion = $issues[0]->getSuggestion();
        self::assertNotNull($suggestion);
        self::assertStringContainsString('(admin_id, action, createdAt)', $suggestion->getCode());
    }

    #[Test]
    public function a_full_scan_is_still_reported_as_a_missing_index(): void
    {
        $issues = $this->analyzeWithExplain(['type' => 'ALL', 'key' => null, 'possible_keys' => null, 'rows' => 48225, 'filtered' => 0.03]);

        self::assertCount(1, $issues);
        self::assertNotSame(IssueType::INEFFICIENT_INDEX_USE->value, $issues[0]->getType());
    }

    #[Test]
    public function the_share_of_rows_kept_is_configurable(): void
    {
        $config = new MissingIndexAnalyzerConfig(inefficientIndexMaxFilteredPercent: 60.0);

        self::assertCount(1, $this->analyzeWithExplain(['type' => 'ref', 'rows' => 48225, 'filtered' => 50.0], $config));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return list<\AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyzeWithExplain(array $overrides, MissingIndexAnalyzerConfig $config = new MissingIndexAnalyzerConfig(), string $sql = self::SQL): array
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAllAssociative')->willReturn([array_merge([
            'id' => 1,
            'select_type' => 'SIMPLE',
            'table' => 'o0_',
            'type' => 'ref',
            'possible_keys' => 'idx_customer',
            'key' => 'idx_customer',
            'key_len' => '4',
            'ref' => 'const',
            'rows' => 48225,
            'filtered' => 0.03,
            'Extra' => 'Using where',
        ], $overrides)]);

        // Only the database boundary is replayed: the analyzer reads a real MySQL EXPLAIN row.
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeQuery')->willReturn($result);

        $analyzer = new MissingIndexAnalyzer(
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 3) . '/src/Template/Suggestions', new NullLogger())),
            $connection,
            $config,
        );

        return array_values($analyzer->analyze(QueryDataBuilder::create()->addQuery($sql, self::SLOW_QUERY_SECONDS)->build())->toArray());
    }
}
