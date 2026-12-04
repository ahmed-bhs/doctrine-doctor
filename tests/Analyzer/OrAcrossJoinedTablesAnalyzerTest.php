<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\OrAcrossJoinedTablesAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CartesianFetchJoinTest\Conference;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An OR whose branches filter different joined tables can only be checked once the rows are joined,
 * so no index on either table narrows the join first.
 */
#[CoversClass(OrAcrossJoinedTablesAnalyzer::class)]
final class OrAcrossJoinedTablesAnalyzerTest extends TestCase
{
    private const string USER_ACCESS = 'SELECT d0_.id, d0_.title FROM document d0_ '
        . 'LEFT JOIN document_share s1_ ON s1_.document_id = d0_.id '
        . 'LEFT JOIN folder f2_ ON d0_.folder_id = f2_.id '
        . 'LEFT JOIN team t3_ ON f2_.team_id = t3_.id '
        . 'LEFT JOIN app_user u4_ ON u4_.team_id = t3_.id ';

    // The profiler records durations in seconds.
    private const float NOTICEABLE_SECONDS = 0.025;

    private const float FAST_SECONDS = 0.002;

    private const float SLOW_SECONDS = 0.4;

    private OrAcrossJoinedTablesAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new OrAcrossJoinedTablesAnalyzer(
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orAcrossJoinedTables(): iterable
    {
        yield 'two joined tables' => [self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ? ORDER BY d0_.title ASC'];
        yield 'root table and joined table' => ['SELECT o0_.id FROM orders o0_ INNER JOIN customer c1_ ON o0_.customer_id = c1_.id '
            . "WHERE o0_.status = 'shipped' OR c1_.country = 'US'"];
        yield 'wrapped in parentheses' => [self::USER_ACCESS . 'WHERE (s1_.user_id = ? OR u4_.id = ?)'];
        yield 'beside another condition' => [self::USER_ACCESS . 'WHERE (s1_.user_id = ? OR u4_.id = ?) AND d0_.archived_at IS NULL'];
        yield 'three branches' => [self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ? OR d0_.public = 1'];
    }

    #[Test]
    #[DataProvider('orAcrossJoinedTables')]
    public function it_flags_an_or_whose_branches_filter_different_joined_tables(string $sql): void
    {
        $issues = $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql, self::NOTICEABLE_SECONDS)->build())->toArray();

        self::assertCount(1, $issues);
        self::assertSame(IssueType::OR_ACROSS_JOINED_TABLES->value, $issues[0]->getType());
        self::assertSame('warning', $issues[0]->getSeverity()->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orThatCanUseAnIndex(): iterable
    {
        yield 'no join' => ["SELECT o0_.id FROM orders o0_ WHERE o0_.status = 'shipped' OR o0_.status = 'paid'"];
        yield 'same table in every branch' => ['SELECT o0_.id FROM orders o0_ INNER JOIN customer c1_ ON o0_.customer_id = c1_.id '
            . "WHERE o0_.status = 'shipped' OR o0_.total > 100"];
        yield 'or inside one table under an and' => ['SELECT o0_.id FROM orders o0_ INNER JOIN customer c1_ ON o0_.customer_id = c1_.id '
            . "WHERE c1_.country = 'US' AND (o0_.status = 'shipped' OR o0_.status = 'paid')"];
        yield 'branches moved into in subqueries' => ['SELECT d0_.id FROM document d0_ LEFT JOIN folder f1_ ON d0_.folder_id = f1_.id '
            . 'WHERE d0_.id IN (SELECT s2_.document_id FROM document_share s2_ WHERE s2_.user_id = ?) '
            . 'OR d0_.id IN (SELECT d3_.id FROM document d3_ INNER JOIN app_user u4_ ON u4_.team_id = d3_.team_id WHERE u4_.id = ?)'];
        yield 'or inside a subquery only' => ['SELECT o0_.id FROM orders o0_ INNER JOIN customer c1_ ON o0_.customer_id = c1_.id '
            . 'WHERE o0_.id IN (SELECT o2_.id FROM orders o2_ INNER JOIN refund r3_ ON r3_.order_id = o2_.id WHERE o2_.total > 10 OR r3_.amount > 5)'];
        yield 'or in a join condition' => ['SELECT o0_.id FROM orders o0_ LEFT JOIN customer c1_ ON (o0_.customer_id = c1_.id OR o0_.payer_id = c1_.id) '
            . 'WHERE o0_.total > 100'];
        yield 'or word inside a literal' => ['SELECT o0_.id FROM orders o0_ INNER JOIN customer c1_ ON o0_.customer_id = c1_.id '
            . "WHERE o0_.note = 'a OR c1_.country = b'"];
        yield 'not a select' => ["UPDATE orders o0_ INNER JOIN customer c1_ ON o0_.customer_id = c1_.id SET o0_.flag = 1 WHERE o0_.status = 'x' OR c1_.country = 'US'"];
    }

    #[Test]
    #[DataProvider('orThatCanUseAnIndex')]
    public function it_ignores_an_or_that_does_not_span_joined_tables(string $sql): void
    {
        self::assertCount(0, $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql, self::NOTICEABLE_SECONDS)->build()));
    }

    #[Test]
    public function it_reports_the_same_query_once(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = 1 OR u4_.id = 1', self::NOTICEABLE_SECONDS)
            ->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = 2 OR u4_.id = 2', self::NOTICEABLE_SECONDS)
            ->build();

        self::assertCount(1, $this->analyzer->analyze($queries));
    }

    #[Test]
    public function it_flags_the_sql_doctrine_generates_for_an_or_across_two_associations(): void
    {
        $entityManager = PlatformAnalyzerTestHelper::createTestEntityManager();
        $sql = $entityManager->createQueryBuilder()
            ->select('c')
            ->from(Conference::class, 'c')
            ->leftJoin('c.speakers', 'speaker')
            ->leftJoin('c.sponsors', 'sponsor')
            ->where('speaker.name = :name OR sponsor.name = :name')
            ->getQuery()
            ->getSQL();
        self::assertIsString($sql);

        self::assertCount(1, $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql, self::NOTICEABLE_SECONDS)->build()));
    }

    #[Test]
    public function its_suggestion_moves_each_branch_into_an_in_subquery(): void
    {
        $issues = $this->analyzer->analyze(QueryDataBuilder::create()
            ->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ?', self::NOTICEABLE_SECONDS)
            ->build())->toArray();

        $suggestion = $issues[0]->getSuggestion();
        self::assertNotNull($suggestion);
        self::assertStringContainsString('IN (', $suggestion->getCode());
        self::assertStringContainsString('getDQL()', $suggestion->getCode());
    }

    #[Test]
    public function its_description_names_the_tables_of_each_branch(): void
    {
        $issues = $this->analyzer->analyze(QueryDataBuilder::create()
            ->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ?', self::NOTICEABLE_SECONDS)
            ->build())->toArray();

        self::assertStringContainsString('document_share', $issues[0]->getDescription());
        self::assertStringContainsString('app_user', $issues[0]->getDescription());
    }

    #[Test]
    public function it_ignores_a_query_too_fast_to_matter(): void
    {
        $queries = QueryDataBuilder::create()->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ?', self::FAST_SECONDS)->build();

        self::assertCount(0, $this->analyzer->analyze($queries));
    }

    #[Test]
    public function it_is_critical_on_a_slow_query(): void
    {
        $queries = QueryDataBuilder::create()->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ?', self::SLOW_SECONDS)->build();

        self::assertSame('critical', $this->analyzer->analyze($queries)->toArray()[0]->getSeverity()->value);
    }

    #[Test]
    public function its_thresholds_are_configurable(): void
    {
        $analyzer = new OrAcrossJoinedTablesAnalyzer(
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
            minExecutionTimeMs: 0.0,
            criticalExecutionTimeMs: 1.0,
        );
        $queries = QueryDataBuilder::create()->addQuery(self::USER_ACCESS . 'WHERE s1_.user_id = ? OR u4_.id = ?', self::FAST_SECONDS)->build();

        self::assertSame('critical', $analyzer->analyze($queries)->toArray()[0]->getSeverity()->value);
    }
}
