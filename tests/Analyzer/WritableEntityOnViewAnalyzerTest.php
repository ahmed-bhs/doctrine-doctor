<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\WritableEntityOnViewAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(WritableEntityOnViewAnalyzer::class)]
final class WritableEntityOnViewAnalyzerTest extends TestCase
{
    #[Test]
    public function only_the_writable_entity_on_a_view_is_reported(): void
    {
        $entityManager = PlatformAnalyzerTestHelper::createTestEntityManager([\dirname(__DIR__) . '/Fixtures/Entity/EntityOnViewTest']);
        $connection = $entityManager->getConnection();
        $connection->executeStatement('CREATE TABLE ov_article (id INTEGER PRIMARY KEY, title VARCHAR(255) NOT NULL)');
        $connection->executeStatement('CREATE VIEW ov_published_article AS SELECT id, title FROM ov_article');
        $connection->executeStatement('CREATE VIEW ov_article_stat AS SELECT id, 1 AS total FROM ov_article');

        $analyzer = new WritableEntityOnViewAnalyzer(
            $entityManager,
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());

        // Article is a table, ArticleStat is a view already marked readOnly.
        self::assertCount(1, $issues);
        self::assertSame(IssueType::WRITABLE_ENTITY_ON_VIEW->value, $issues[0]->getType());
        self::assertSame('Entity on a View Without readOnly: PublishedArticle', $issues[0]->getTitle());
        self::assertStringContainsString('#[ORM\\Entity(readOnly: true)]', $issues[0]->getSuggestion()?->getCode() ?? '');
    }
}
