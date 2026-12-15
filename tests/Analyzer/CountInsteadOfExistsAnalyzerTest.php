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
use AhmedBhs\DoctrineDoctor\Analyzer\Performance\CountInsteadOfExistsAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CountInsteadOfExistsAnalyzer::class)]
final class CountInsteadOfExistsAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_only_the_counts_compared_with_zero(): void
    {
        $analyzer = new CountInsteadOfExistsAnalyzer(
            new ProjectSourceScanner(__DIR__ . '/../Fixtures/CountExistsProject', ['App']),
            PlatformAnalyzerTestHelper::createSuggestionFactory(),
            PlatformAnalyzerTestHelper::createIssueFactory(),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());

        self::assertSame([
            'Count Instead of Exists: SignupChecker::emailTaken()',
            'Count Instead of Exists: SignupChecker::hasOpenOrders()',
        ], array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $issues));
        self::assertSame(IssueType::COUNT_INSTEAD_OF_EXISTS->value, $issues[0]->getType());
        self::assertSame(31, $issues[0]->getData()['line']);
    }
}
