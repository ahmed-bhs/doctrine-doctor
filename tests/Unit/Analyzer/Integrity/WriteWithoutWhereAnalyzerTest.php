<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\WriteWithoutWhereAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An UPDATE or DELETE without WHERE applies to every row of its table.
 */
final class WriteWithoutWhereAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_a_delete_without_where_as_critical(): void
    {
        $issues = $this->analyze('DELETE FROM cart_item');

        self::assertCount(1, $issues);
        self::assertSame(IssueType::WRITE_WITHOUT_WHERE->value, $issues[0]->getType());
        self::assertSame('DELETE Without WHERE: cart_item', $issues[0]->getTitle());
        self::assertSame('critical', $issues[0]->getSeverity()->value);
        self::assertStringContainsString('if ([] === $ids)', $issues[0]->getSuggestion()?->getCode() ?? '');
    }

    #[Test]
    public function it_reports_an_update_without_where_as_a_warning(): void
    {
        $issues = $this->analyze('UPDATE product SET stock = ?');

        self::assertCount(1, $issues);
        self::assertSame('UPDATE Without WHERE: product', $issues[0]->getTitle());
        self::assertSame('warning', $issues[0]->getSeverity()->value);
    }

    #[Test]
    public function it_ignores_a_where_inside_a_subquery_of_the_set_clause(): void
    {
        self::assertCount(1, $this->analyze('UPDATE product SET stock = (SELECT SUM(q) FROM stock_move WHERE stock_move.sku = product.sku)'));
    }

    #[Test]
    public function it_groups_the_same_write_repeated_in_a_request(): void
    {
        $issues = $this->analyze('DELETE FROM cart_item', 'DELETE FROM cart_item', 'UPDATE product SET stock = 0');

        self::assertCount(2, $issues);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filteredWrites(): iterable
    {
        yield 'DELETE with WHERE' => ['DELETE FROM cart_item WHERE cart_id = ?'];
        yield 'UPDATE with WHERE' => ['UPDATE product SET stock = ? WHERE id = ?'];
        yield 'quoted table with WHERE' => ['UPDATE "order" SET status = ? WHERE id IN (SELECT id FROM t)'];
        yield 'multi-table DELETE filtered by its JOIN' => ['DELETE a FROM cart_item a INNER JOIN cart b ON a.cart_id = b.id'];
        yield 'purge in batches' => ['DELETE FROM audit_log ORDER BY id LIMIT 1000'];
        yield 'class table inheritance temporary table' => ['DELETE FROM product_id_tmp'];
        yield 'SELECT' => ['SELECT * FROM product'];
        yield 'INSERT' => ['INSERT INTO product (name) VALUES (?)'];
    }

    #[Test]
    #[DataProvider('filteredWrites')]
    public function it_stays_silent_for_a_write_that_is_filtered_or_bounded(string $sql): void
    {
        self::assertCount(0, $this->analyze($sql));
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

        $analyzer = new WriteWithoutWhereAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory());

        return array_values($analyzer->analyze($queries->build())->toArray());
    }
}
