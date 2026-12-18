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
use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\QueryBuilderConditionReplacedAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueryBuilderConditionReplacedAnalyzer::class)]
final class QueryBuilderConditionReplacedAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_a_where_or_having_that_drops_the_conditions_before_it(): void
    {
        $analyzer = new QueryBuilderConditionReplacedAnalyzer(
            new ProjectSourceScanner(__DIR__ . '/../Fixtures/ConditionReplacedProject', ['App']),
            PlatformAnalyzerTestHelper::createSuggestionFactory(),
            PlatformAnalyzerTestHelper::createIssueFactory(),
        );

        $issues = array_values($analyzer->analyzeMetadata()->toArray());

        self::assertSame([
            'Condition Replaced: ExamQueries::replacedInTheChain() drops e.enabled = 1',
            'Condition Replaced: ExamQueries::replacedByTheNextStatement() drops e.enabled = 1',
            'Condition Replaced: ExamQueries::havingReplaced() drops COUNT(e) > 1',
        ], array_map(static fn (IssueInterface $issue): string => $issue->getTitle(), $issues));
        self::assertSame(IssueType::QUERY_BUILDER_CONDITION_REPLACED->value, $issues[0]->getType());
        self::assertSame(25, $issues[0]->getData()['line']);
    }
}
