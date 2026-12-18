<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\ProjectSourceScanner;
use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\CounterUpdatedInPhpAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CounterUpdatedInPhpAnalyzer::class)]
final class CounterUpdatedInPhpAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_a_numeric_column_read_changed_and_written_back_without_a_lock(): void
    {
        $project = __DIR__ . '/../Fixtures/CounterProject';
        $analyzer = new CounterUpdatedInPhpAnalyzer(
            PlatformAnalyzerTestHelper::createTestEntityManager([$project . '/App']),
            new ProjectSourceScanner($project, ['App']),
            PlatformAnalyzerTestHelper::createSuggestionFactory(),
            PlatformAnalyzerTestHelper::createIssueFactory(),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());

        self::assertSame(
            [
                'Counter Updated in PHP: Account::$loginFailure in LoginListener::onFailure()',
                'Counter Updated in PHP: Account::$loginFailure in LoginListener::shift()',
            ],
            array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $issues),
        );
        self::assertSame(IssueType::COUNTER_UPDATED_IN_PHP->value, $issues[0]->getType());
        self::assertStringContainsString('getLoginFailure() + 1', $issues[0]->getDescription());
        self::assertStringContainsString("SET a.loginFailure = a.loginFailure + 1", $issues[0]->getSuggestion()?->getCode() ?? '');
        self::assertStringNotContainsString('for each row of a loop', $issues[0]->getDescription());
        self::assertStringContainsString('for each row of a loop', $issues[1]->getDescription());
        self::assertStringContainsString("SET a.loginFailure = a.loginFailure - 1 WHERE ...", $issues[1]->getSuggestion()?->getCode() ?? '');
    }
}
