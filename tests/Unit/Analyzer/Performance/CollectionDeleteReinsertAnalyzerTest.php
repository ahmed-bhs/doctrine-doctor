<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\CollectionDeleteReinsertAnalyzer;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A ManyToMany collection replaced or cleared before a flush makes Doctrine
 * delete every join row of the owner and insert each element again.
 */
final class CollectionDeleteReinsertAnalyzerTest extends TestCase
{
    private const string DELETE_OWNER = 'DELETE FROM article_label WHERE article_id = ?';

    private const string INSERT_ROW = 'INSERT INTO article_label (article_id, label_id) VALUES (?, ?)';

    #[Test]
    public function it_reports_every_row_of_an_owner_deleted_then_inserted_back(): void
    {
        $issues = $this->analyze($this->rewrite(1, 5)->build());

        self::assertCount(1, $issues);
        self::assertSame(IssueType::COLLECTION_DELETE_REINSERT->value, $issues[0]->getType());
        self::assertStringContainsString('article_label', $issues[0]->getTitle());
        self::assertStringContainsString('5 rows', $issues[0]->getTitle());
        self::assertNotNull($issues[0]->getSuggestion());
    }

    #[Test]
    public function it_stays_silent_below_the_minimum_of_reinserted_rows(): void
    {
        self::assertCount(0, $this->analyze($this->rewrite(1, 4)->build()));
    }

    #[Test]
    public function it_stays_silent_for_a_collection_changed_in_place(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQueryWithParams('DELETE FROM article_label WHERE article_id = ? AND label_id = ?', [1, 3]);
        for ($label = 10; $label < 16; ++$label) {
            $queries->addQueryWithParams(self::INSERT_ROW, [1, $label]);
        }

        self::assertCount(0, $this->analyze($queries->build()));
    }

    #[Test]
    public function it_only_counts_the_rows_inserted_for_the_deleted_owner(): void
    {
        $queries = QueryDataBuilder::create()->addQueryWithParams(self::DELETE_OWNER, [1]);
        for ($label = 1; $label <= 6; ++$label) {
            $queries->addQueryWithParams(self::INSERT_ROW, [2, $label]);
        }

        self::assertCount(0, $this->analyze($queries->build()));
    }

    #[Test]
    public function it_groups_the_owners_rewritten_in_one_request(): void
    {
        $queries = $this->rewrite(1, 5);
        $queries->addQueryWithParams(self::DELETE_OWNER, [2]);
        for ($label = 1; $label <= 7; ++$label) {
            $queries->addQueryWithParams(self::INSERT_ROW, [2, $label]);
        }

        $issues = $this->analyze($queries->build());

        self::assertCount(1, $issues);
        self::assertStringContainsString('12 rows', $issues[0]->getTitle());
        self::assertStringContainsString('2 owners', $issues[0]->getDescription());
    }

    #[Test]
    public function it_names_the_association_from_the_mapping(): void
    {
        $issues = $this->analyze($this->rewrite(1, 5)->build());

        self::assertStringContainsString('Article::$labels', $issues[0]->getDescription());
    }

    #[Test]
    public function it_matches_by_position_when_parameters_are_missing(): void
    {
        $queries = QueryDataBuilder::create()->addQuery(self::DELETE_OWNER);
        for ($i = 0; $i < 5; ++$i) {
            $queries->addQuery(self::INSERT_ROW);
        }

        $analyzer = new CollectionDeleteReinsertAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory());

        self::assertCount(1, $analyzer->analyze($queries->build()));
    }

    #[Test]
    public function it_ignores_a_delete_with_other_conditions(): void
    {
        $queries = QueryDataBuilder::create()->addQueryWithParams('DELETE FROM article_label WHERE article_id > ?', [1]);
        for ($label = 1; $label <= 6; ++$label) {
            $queries->addQueryWithParams(self::INSERT_ROW, [1, $label]);
        }

        self::assertCount(0, $this->analyze($queries->build()));
    }

    private function rewrite(int $owner, int $rows): QueryDataBuilder
    {
        $queries = QueryDataBuilder::create()->addQueryWithParams(self::DELETE_OWNER, [$owner]);
        for ($label = 1; $label <= $rows; ++$label) {
            $queries->addQueryWithParams(self::INSERT_ROW, [$owner, $label]);
        }

        return $queries;
    }

    /**
     * @return list<IssueInterface>
     */
    private function analyze(QueryDataCollection $queries): array
    {
        $analyzer = new CollectionDeleteReinsertAnalyzer(
            PlatformAnalyzerTestHelper::createSuggestionFactory(),
            PlatformAnalyzerTestHelper::createTestEntityManager([__DIR__ . '/../../../Fixtures/Entity/CollectionReplaceTest']),
        );

        return array_values($analyzer->analyze($queries)->toArray());
    }
}
