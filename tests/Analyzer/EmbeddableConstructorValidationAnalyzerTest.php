<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\EmbeddableConstructorValidationAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(EmbeddableConstructorValidationAnalyzer::class)]
final class EmbeddableConstructorValidationAnalyzerTest extends TestCase
{
    #[Test]
    public function only_the_embeddable_whose_constructor_throws_is_reported(): void
    {
        $analyzer = new EmbeddableConstructorValidationAnalyzer(
            PlatformAnalyzerTestHelper::createTestEntityManager([\dirname(__DIR__) . '/Fixtures/Entity/EmbeddableValidationTest']),
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());

        // Address only mentions "throw" in a comment.
        self::assertCount(1, $issues);
        self::assertSame(IssueType::EMBEDDABLE_CONSTRUCTOR_VALIDATION->value, $issues[0]->getType());
        self::assertSame('Embeddable Validated Only in Its Constructor: Email', $issues[0]->getTitle());
        self::assertStringContainsString('final class EmailType extends StringType', $issues[0]->getSuggestion()?->getCode() ?? '');
    }
}
