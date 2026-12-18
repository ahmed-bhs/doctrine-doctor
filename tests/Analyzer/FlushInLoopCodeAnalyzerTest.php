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
use AhmedBhs\DoctrineDoctor\Analyzer\Performance\FlushInLoopCodeAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FlushInLoopCodeAnalyzer::class)]
final class FlushInLoopCodeAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_a_flush_in_a_loop_of_a_method_that_never_clears(): void
    {
        $project = __DIR__ . '/../Fixtures/FlushLoopProject';
        $analyzer = new FlushInLoopCodeAnalyzer(
            new ProjectSourceScanner($project, ['App']),
            PlatformAnalyzerTestHelper::createSuggestionFactory(),
            PlatformAnalyzerTestHelper::createIssueFactory(),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());
        usort($issues, static fn (IssueInterface $a, IssueInterface $b): int => strcmp($a->getTitle(), $b->getTitle()));

        self::assertSame(
            ['flush() in a Loop Without clear(): SyncCommand::syncAll()', 'flush() in a Loop Without clear(): TagController::save()'],
            array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $issues),
        );
        self::assertSame(IssueType::FLUSH_IN_LOOP_CODE->value, $issues[0]->getType());
        self::assertSame('warning', $issues[0]->getSeverity()->getValue(), 'a command walks unbounded data');
        self::assertSame('info', $issues[1]->getSeverity()->getValue());
        self::assertStringContainsString('every entity loaded since the start', $issues[0]->getDescription());
        self::assertStringContainsString('clear()', $issues[0]->getSuggestion()?->getCode() ?? '');
    }
}
