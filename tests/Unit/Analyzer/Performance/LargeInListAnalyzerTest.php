<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\LargeInListAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Doctrine binds one placeholder per value of an array parameter: a list of
 * thousands of ids makes a huge statement, and one past 65,535 parameters fails.
 */
final class LargeInListAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_an_in_list_of_thousands_of_placeholders(): void
    {
        $issues = $this->analyze($this->select(1500));

        self::assertCount(1, $issues);
        self::assertSame(IssueType::LARGE_IN_LIST->value, $issues[0]->getType());
        self::assertSame('Large IN List: 1500 Values on o0_.customer_id', $issues[0]->getTitle());
        self::assertSame('warning', $issues[0]->getSeverity()->value);
        self::assertStringContainsString('65535', $issues[0]->getDescription());
    }

    #[Test]
    public function it_is_critical_from_the_critical_threshold(): void
    {
        self::assertSame('critical', $this->analyze($this->select(10000))[0]->getSeverity()->value);
    }

    #[Test]
    public function it_stays_silent_below_the_threshold(): void
    {
        self::assertCount(0, $this->analyze($this->select(999)));
    }

    #[Test]
    public function it_counts_literal_values_and_ignores_commas_inside_strings(): void
    {
        $values = implode(', ', array_map(static fn (int $i): string => "'a,b" . $i . "'", range(1, 999)));

        self::assertCount(0, $this->analyze(sprintf('SELECT * FROM tag WHERE name IN (%s)', $values)));
        self::assertCount(1, $this->analyze(sprintf('SELECT * FROM tag WHERE id IN (%s)', implode(', ', range(1, 1200)))));
    }

    #[Test]
    public function it_ignores_a_subquery(): void
    {
        self::assertCount(0, $this->analyze('SELECT * FROM order_line WHERE order_id IN (SELECT id FROM orders WHERE paid_at >= ?)'));
    }

    #[Test]
    public function it_groups_the_same_lookup_with_lists_of_other_sizes(): void
    {
        $issues = $this->analyze($this->select(1500), $this->select(3000), $this->select(2000));

        self::assertCount(1, $issues);
        self::assertStringContainsString('3000 Values', $issues[0]->getTitle());
    }

    private function select(int $size): string
    {
        return sprintf('SELECT o0_.id AS id_0 FROM orders o0_ WHERE o0_.customer_id IN (%s)', implode(', ', array_fill(0, $size, '?')));
    }

    /**
     * @return list<IssueInterface>
     */
    private function analyze(string ...$sqls): array
    {
        $queries = QueryDataBuilder::create();
        foreach ($sqls as $sql) {
            $queries->addQuery($sql);
        }

        $analyzer = new LargeInListAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory());

        return array_values($analyzer->analyze($queries->build())->toArray());
    }
}
