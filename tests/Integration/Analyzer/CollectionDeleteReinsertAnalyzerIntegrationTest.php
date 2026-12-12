<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\CollectionDeleteReinsertAnalyzer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CollectionReplaceTest\Article;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CollectionReplaceTest\Label;
use AhmedBhs\DoctrineDoctor\Tests\Integration\DatabaseTestCase;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Runs the analyzer on the SQL Doctrine writes when an article swaps one of its
 * five labels: replaced or cleared, the collection is written again in full;
 * changed in place, only the swapped label is.
 */
final class CollectionDeleteReinsertAnalyzerIntegrationTest extends DatabaseTestCase
{
    private CollectionDeleteReinsertAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->analyzer = new CollectionDeleteReinsertAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory(), $this->entityManager);
        $this->createSchema([Article::class, Label::class]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function collectionsWrittenAgain(): iterable
    {
        yield 'collection replaced by a new ArrayCollection' => ['replaceLabels'];
        yield 'collection cleared then filled again' => ['clearAndAddLabels'];
    }

    #[Test]
    #[DataProvider('collectionsWrittenAgain')]
    public function it_reports_a_collection_written_again_in_full(string $method): void
    {
        $this->swapOneLabel($method);

        $issues = array_values($this->analyzer->analyze($this->stopQueryCollection())->toArray());

        self::assertCount(1, $issues);
        self::assertStringContainsString('article_label', $issues[0]->getTitle());
        self::assertStringContainsString(Article::class . '::$labels', $issues[0]->getDescription());
    }

    #[Test]
    public function it_stays_silent_for_the_same_change_made_in_place(): void
    {
        $this->swapOneLabel('syncLabels');

        self::assertCount(0, $this->analyzer->analyze($this->stopQueryCollection()));
    }

    private function swapOneLabel(string $method): void
    {
        $labels = array_map(static fn (int $i): Label => new Label('label ' . $i), range(1, 6));
        $article = new Article();
        foreach ($labels as $label) {
            $this->entityManager->persist($label);
        }
        $this->entityManager->persist($article);
        $article->syncLabels(array_slice($labels, 0, 5));
        $this->entityManager->flush();

        $articleId = $article->getId();
        $sixthId = $labels[5]->getId();
        $this->entityManager->clear();

        $article = $this->entityManager->find(Article::class, $articleId);
        self::assertNotNull($article);
        $sixth = $this->entityManager->find(Label::class, $sixthId);
        self::assertNotNull($sixth);
        $kept = array_values($article->getLabels()->slice(0, 4));

        $this->startQueryCollection();
        $article->{$method}([...$kept, $sixth]);
        $this->entityManager->flush();
    }
}
