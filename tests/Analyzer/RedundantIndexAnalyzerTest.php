<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\RedundantIndexAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * An index whose columns another index of the table starts with costs a write
 * on every change and serves no query the other one cannot.
 */
#[CoversClass(RedundantIndexAnalyzer::class)]
final class RedundantIndexAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_each_declared_index_another_one_already_provides(): void
    {
        $titles = array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $this->analyze());
        sort($titles);

        self::assertSame([
            'Redundant Index: invoice.idx_customer',
            'Redundant Index: invoice.idx_id',
            'Redundant Index: invoice.idx_number',
        ], $titles);
    }

    #[Test]
    public function it_names_the_index_that_covers_it(): void
    {
        $issues = $this->issuesByTitle();

        self::assertSame(IssueType::REDUNDANT_INDEX->value, $issues['Redundant Index: invoice.idx_customer']->getType());
        self::assertStringContainsString('<code>idx_customer_status</code> (<code>customer_id, status</code>)', $issues['Redundant Index: invoice.idx_customer']->getDescription());
        self::assertStringContainsString('the primary key (<code>id</code>)', $issues['Redundant Index: invoice.idx_id']->getDescription());
        self::assertStringContainsString('(<code>number</code>)', $issues['Redundant Index: invoice.idx_number']->getDescription());
        self::assertStringContainsString("#[ORM\\Index(name: 'idx_customer', columns: ['customer_id'])] // remove", html_entity_decode($issues['Redundant Index: invoice.idx_customer']->getSuggestion()?->getCode() ?? '', ENT_QUOTES));
    }

    #[Test]
    public function it_leaves_alone_partial_indexes_columns_in_another_order_and_indexes_dbal_already_merges(): void
    {
        $titles = array_keys($this->issuesByTitle());

        // Partial index on customer_id, (status, created_at) vs (created_at), (paid_at, amount) vs (amount, paid_at),
        // and idx_reference, which DBAL replaces with the unique constraint on the same column.
        foreach (['idx_open_customer', 'idx_created', 'idx_status_created', 'idx_paid_amount', 'idx_amount_paid', 'idx_reference'] as $index) {
            foreach ($titles as $title) {
                self::assertStringNotContainsString('.' . $index, $title);
            }
        }
    }

    /**
     * @return array<string, IssueInterface>
     */
    private function issuesByTitle(): array
    {
        $issues = [];
        foreach ($this->analyze() as $issue) {
            $issues[$issue->getTitle()] = $issue;
        }

        return $issues;
    }

    /**
     * @return list<IssueInterface>
     */
    private function analyze(): array
    {
        $analyzer = new RedundantIndexAnalyzer(
            PlatformAnalyzerTestHelper::createTestEntityManager([\dirname(__DIR__) . '/Fixtures/Entity/RedundantIndexTest']),
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );

        return array_values($analyzer->analyzeMetadata()->toArray());
    }
}
