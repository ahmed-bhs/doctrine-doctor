<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\LargeInListAnalyzer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\User;
use AhmedBhs\DoctrineDoctor\Tests\Integration\DatabaseTestCase;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use PHPUnit\Framework\Attributes\Test;

/**
 * Runs the analyzer on the SQL Doctrine writes for a QueryBuilder `IN (:ids)`
 * bound to a large array, and on the same lookup written as a subquery.
 */
final class LargeInListAnalyzerIntegrationTest extends DatabaseTestCase
{
    private LargeInListAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->analyzer = new LargeInListAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory());
        $this->createSchema([User::class]);
    }

    #[Test]
    public function it_reports_an_array_parameter_of_thousands_of_ids(): void
    {
        $this->startQueryCollection();

        $this->entityManager->createQueryBuilder()
            ->select('u')->from(User::class, 'u')
            ->where('u.id IN (:ids)')->setParameter('ids', range(1, 2000))
            ->getQuery()->getResult();

        $issues = array_values($this->analyzer->analyze($this->stopQueryCollection())->toArray());

        self::assertCount(1, $issues);
        self::assertStringContainsString('2000 Values', $issues[0]->getTitle());
    }

    #[Test]
    public function it_stays_silent_for_the_same_lookup_written_as_a_subquery(): void
    {
        $this->startQueryCollection();

        $ids = $this->entityManager->createQueryBuilder()
            ->select('candidate.id')->from(User::class, 'candidate')->where('candidate.name LIKE :name')
            ->getDQL();

        $this->entityManager->createQueryBuilder()
            ->select('u')->from(User::class, 'u')
            ->where(sprintf('u.id IN (%s)', $ids))->setParameter('name', 'A%')
            ->getQuery()->getResult();

        self::assertCount(0, $this->analyzer->analyze($this->stopQueryCollection()));
    }
}
