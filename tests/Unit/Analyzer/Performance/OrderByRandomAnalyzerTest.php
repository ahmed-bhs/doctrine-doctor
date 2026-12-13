<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\OrderByRandomAnalyzer;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OrderByRandomAnalyzerTest extends TestCase
{
    #[Test]
    public function it_reports_order_by_rand_and_random(): void
    {
        $issues = $this->analyze(
            'SELECT p0_.id AS id_0 FROM product p0_ ORDER BY RAND() ASC LIMIT 5',
            'SELECT p0_.id AS id_0 FROM product p0_ ORDER BY RAND() ASC LIMIT 5',
            'SELECT b0_.id AS id_0 FROM banner b0_ WHERE b0_.active = ? ORDER BY b0_.weight DESC, random() LIMIT 1',
        );

        self::assertCount(2, $issues);
        self::assertSame(IssueType::ORDER_BY_RANDOM->value, $issues[0]->getType());
        self::assertSame('ORDER BY RAND(): product', $issues[0]->getTitle());
        self::assertSame('ORDER BY RANDOM(): banner', $issues[1]->getTitle());
    }

    #[Test]
    public function it_ignores_a_random_value_outside_the_order_by(): void
    {
        self::assertCount(0, $this->analyze(
            'SELECT RAND() AS r, p0_.id FROM product p0_ ORDER BY p0_.id',
            'UPDATE token SET seed = RANDOM() WHERE id = ?',
        ));
    }

    /**
     * @return list<IssueInterface>
     */
    private function analyze(string ...$sqls): array
    {
        $queries = QueryDataBuilder::create();
        foreach ($sqls as $sql) {
            $queries->addQuery($sql);
        }

        return array_values(new OrderByRandomAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory())->analyze($queries->build())->toArray());
    }
}
