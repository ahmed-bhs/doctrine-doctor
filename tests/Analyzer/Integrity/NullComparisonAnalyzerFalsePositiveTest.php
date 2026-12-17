<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\NullComparisonAnalyzer;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NullComparisonAnalyzerFalsePositiveTest extends TestCase
{
    private NullComparisonAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new NullComparisonAnalyzer(
            PlatformAnalyzerTestHelper::createSuggestionFactory(),
            PlatformAnalyzerTestHelper::createIssueFactory(),
        );
    }

    #[Test]
    public function it_falsely_flags_null_comparison_inside_string_literal(): void
    {
        $sql = "INSERT INTO audit_log (message) VALUES ('field = NULL means missing data')";

        $collection = QueryDataBuilder::create()->addQuery($sql)->build();
        $issues = $this->analyzer->analyze($collection);

        self::assertCount(0, $issues->toArray(), 'Should not flag = NULL inside a string literal');
    }

    #[Test]
    public function it_falsely_flags_null_comparison_in_case_expression_string(): void
    {
        $sql = "SELECT CASE WHEN status = 'active' THEN 'ok' ELSE 'status = NULL' END FROM users";

        $collection = QueryDataBuilder::create()->addQuery($sql)->build();
        $issues = $this->analyzer->analyze($collection);

        self::assertCount(0, $issues->toArray(), 'Should not flag = NULL inside a CASE string value');
    }

    #[Test]
    public function it_does_not_flag_a_column_set_to_null_by_an_update(): void
    {
        // What Doctrine flushes when an association is removed: an assignment, not a comparison.
        $collection = QueryDataBuilder::create()
            ->addQueryWithParams('UPDATE tr_group SET image_id = ? WHERE id = ?', [null, 4])
            ->addQuery('UPDATE exam SET doctor_id = NULL, updated_at = NOW() WHERE id = 7')
            ->build();

        self::assertCount(0, $this->analyzer->analyze($collection)->toArray());
    }

    #[Test]
    public function it_still_flags_a_null_comparison_in_the_where_of_an_update(): void
    {
        $collection = QueryDataBuilder::create()
            ->addQueryWithParams('UPDATE exam SET status = ? WHERE doctor_id = ?', ['done', null])
            ->build();

        self::assertCount(1, $this->analyzer->analyze($collection)->toArray());
    }

    #[Test]
    public function it_does_not_flag_a_comparison_whose_null_case_is_handled_by_is_null(): void
    {
        // (s.institution IS NULL OR s.institution = :institution) with no institution: the IS NULL branch matches.
        $collection = QueryDataBuilder::create()
            ->addQueryWithParams(
                'SELECT s0_.id FROM special_day s0_ WHERE (s0_.institution_id IS NULL OR s0_.institution_id = ?)',
                [null],
            )
            ->build();

        self::assertCount(0, $this->analyzer->analyze($collection)->toArray());
    }

    #[Test]
    public function it_correctly_flags_real_null_comparison_in_where(): void
    {
        $sql = 'SELECT * FROM users WHERE deleted_at = NULL';

        $collection = QueryDataBuilder::create()->addQuery($sql)->build();
        $issues = $this->analyzer->analyze($collection);

        self::assertGreaterThan(0, count($issues->toArray()), 'Should flag real = NULL comparison in WHERE');
    }
}
