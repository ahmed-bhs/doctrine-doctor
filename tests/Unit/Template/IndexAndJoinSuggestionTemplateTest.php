<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Template;

use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Suggestions about indexes and joins tell what to look for in a plan, and never recommend
 * a change that can make a filtered query slower.
 */
final class IndexAndJoinSuggestionTemplateTest extends TestCase
{
    private PhpTemplateRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new PhpTemplateRenderer(\dirname(__DIR__, 3) . '/src/Template/Suggestions', new NullLogger());
    }

    #[Test]
    public function a_limit_on_a_filtered_query_comes_with_an_index_on_the_filter_then_the_sort(): void
    {
        $code = $this->render('Performance/order_by_without_limit', [
            'order_by_clause' => 'ORDER BY t0_.created_at DESC',
            'original_query' => 'SELECT t0_.id FROM post t0_ WHERE t0_.author_id = ? ORDER BY t0_.created_at DESC',
            'query_context' => '',
        ]);

        self::assertStringContainsString('setMaxResults(', $code);
        self::assertStringContainsString('#[ORM\Index(columns: [', $code, 'With a WHERE, ORDER BY + LIMIT alone can make the database walk the sort index.');
    }

    #[Test]
    public function a_limit_on_an_unfiltered_query_needs_no_composite_index(): void
    {
        $code = $this->render('Performance/order_by_without_limit', [
            'order_by_clause' => 'ORDER BY t0_.created_at DESC',
            'original_query' => 'SELECT t0_.id FROM post t0_ ORDER BY t0_.created_at DESC',
            'query_context' => '',
        ]);

        self::assertStringNotContainsString('#[ORM\Index(', $code);
    }

    #[Test]
    public function a_composite_missing_index_tells_the_column_order(): void
    {
        $code = $this->render('Performance/missing_index', [
            'table_display' => 'orders t0_',
            'real_table_name' => 'orders',
            'columns_list' => 'customer_id, status',
            'index_name' => 'IDX_ORDERS_CUSTOMER_ID_STATUS',
        ]);

        self::assertStringContainsString('before the ones used in a range', $code);
    }

    #[Test]
    public function a_single_column_missing_index_has_no_column_order_to_tell(): void
    {
        $code = $this->render('Performance/missing_index', [
            'table_display' => 'orders t0_',
            'real_table_name' => 'orders',
            'columns_list' => 'customer_id',
            'index_name' => 'IDX_ORDERS_CUSTOMER_ID',
        ]);

        self::assertStringNotContainsString('before the ones used in a range', $code);
    }

    #[Test]
    public function a_slow_query_lists_what_to_look_for_in_explain_analyze(): void
    {
        $code = $this->render('Performance/query_optimization', [
            'code' => 'SELECT * FROM orders WHERE customer_id = 42',
            'execution_time' => 850.0,
            'threshold' => 100.0,
        ]);

        self::assertStringContainsString('EXPLAIN ANALYZE', $code);
        foreach (['Rows Removed by Filter', 'Join Filter', 'Nested Loop', 'external merge', 'Using filesort'] as $signal) {
            self::assertStringContainsString($signal, $code, sprintf('The slow query suggestion explains the "%s" signal.', $signal));
        }
    }

    #[Test]
    public function a_cartesian_product_suggestion_warns_that_inner_fetch_joins_multiply_rows_too(): void
    {
        $code = $this->render('Performance/multi_step_hydration', [
            'join_count' => 2,
            'tables' => ['speaker', 'sponsor'],
            'sql' => 'SELECT ...',
        ]);

        self::assertStringContainsString('INNER JOIN', $code);
    }

    #[Test]
    public function a_too_many_joins_suggestion_mentions_an_or_across_joined_tables(): void
    {
        $code = $this->render('Performance/join_too_many', [
            'join_count' => 6,
            'sql' => 'SELECT ...',
        ]);

        self::assertStringContainsString(' OR ', $code);
        self::assertStringContainsString('IN (', $code);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): string
    {
        return $this->renderer->render($template, $context)['code'];
    }
}
