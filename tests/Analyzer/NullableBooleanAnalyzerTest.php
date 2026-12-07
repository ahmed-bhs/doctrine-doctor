<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\NullableBooleanAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(NullableBooleanAnalyzer::class)]
final class NullableBooleanAnalyzerTest extends TestCase
{
    #[Test]
    public function only_the_boolean_that_accepts_null_is_reported(): void
    {
        $analyzer = new NullableBooleanAnalyzer(
            PlatformAnalyzerTestHelper::createTestEntityManager([\dirname(__DIR__) . '/Fixtures/Entity/NullableBooleanTest']),
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());

        self::assertCount(1, $issues);
        self::assertSame(IssueType::NULLABLE_BOOLEAN->value, $issues[0]->getType());
        self::assertSame('Nullable Boolean: Quote::$accepted', $issues[0]->getTitle());
        self::assertStringContainsString('enum AcceptedState: string', $issues[0]->getSuggestion()?->getCode() ?? '');
    }
}
