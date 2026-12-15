<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\HavingWithoutAggregateAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SQL as Doctrine writes it for a QueryBuilder with groupBy() and having().
 */
final class HavingWithoutAggregateAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_a_having_on_a_grouped_column(): void
    {
        $issues = $this->analyze('SELECT u0_.name AS name_0, COUNT(u0_.id) AS sclr_1 FROM users u0_ GROUP BY u0_.name HAVING u0_.name = ?');

        self::assertCount(1, $issues);
        self::assertSame(IssueType::HAVING_WITHOUT_AGGREGATE->value, $issues[0]->getType());
        self::assertSame('HAVING Without Aggregate: u0_.name = ?', $issues[0]->getTitle());
    }

    #[Test]
    public function it_reports_the_grouped_part_next_to_an_aggregate_joined_by_and(): void
    {
        $issues = $this->analyze('SELECT u0_.name AS name_0, COUNT(u0_.id) AS sclr_1 FROM users u0_ GROUP BY u0_.name HAVING sclr_1 > 1 AND u0_.name LIKE ?');

        self::assertCount(1, $issues);
        self::assertStringContainsString('u0_.name LIKE ?', $issues[0]->getTitle());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function havingsThatNeedTheGroups(): iterable
    {
        yield 'aggregate' => ['SELECT u0_.name, COUNT(u0_.id) AS sclr_1 FROM users u0_ GROUP BY u0_.name HAVING COUNT(u0_.id) > 1'];
        yield 'select alias of an aggregate' => ['SELECT u0_.name, COUNT(u0_.id) AS sclr_1 FROM users u0_ GROUP BY u0_.name HAVING sclr_1 > 1'];
        yield 'OR with an aggregate' => ['SELECT u0_.name, COUNT(u0_.id) AS sclr_1 FROM users u0_ GROUP BY u0_.name HAVING COUNT(u0_.id) > 1 OR u0_.name = ?'];
        yield 'column not grouped' => ['SELECT u0_.name, COUNT(u0_.id) AS sclr_1 FROM users u0_ GROUP BY u0_.name HAVING u0_.email = ?'];
        yield 'no GROUP BY' => ['SELECT COUNT(u0_.id) AS sclr_0 FROM users u0_ HAVING u0_.name = ?'];
        yield 'no HAVING' => ['SELECT u0_.name, COUNT(u0_.id) FROM users u0_ WHERE u0_.name = ? GROUP BY u0_.name'];
    }

    #[Test]
    #[DataProvider('havingsThatNeedTheGroups')]
    public function it_stays_silent_when_the_condition_needs_the_groups(string $sql): void
    {
        self::assertCount(0, $this->analyze($sql));
    }

    /**
     * @return list<IssueInterface>
     */
    private function analyze(string $sql): array
    {
        $analyzer = new HavingWithoutAggregateAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory());

        return array_values($analyzer->analyze(QueryDataBuilder::create()->addQuery($sql)->build())->toArray());
    }
}
