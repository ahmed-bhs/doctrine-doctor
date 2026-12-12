<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\WriteWithoutWhereAnalyzer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\User;
use AhmedBhs\DoctrineDoctor\Tests\Integration\DatabaseTestCase;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use PHPUnit\Framework\Attributes\Test;

/**
 * Runs the analyzer on the SQL of DQL bulk queries built the usual way: a
 * QueryBuilder that adds its WHERE only when a filter is given.
 */
final class WriteWithoutWhereAnalyzerIntegrationTest extends DatabaseTestCase
{
    private WriteWithoutWhereAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->analyzer = new WriteWithoutWhereAnalyzer(PlatformAnalyzerTestHelper::createSuggestionFactory());
        $this->createSchema([User::class]);
    }

    #[Test]
    public function it_reports_the_bulk_delete_whose_filter_was_empty(): void
    {
        $this->startQueryCollection();
        $this->deleteUsers([]);

        $issues = array_values($this->analyzer->analyze($this->stopQueryCollection())->toArray());

        self::assertCount(1, $issues);
        self::assertSame('DELETE Without WHERE: users', $issues[0]->getTitle());
    }

    #[Test]
    public function it_stays_silent_when_the_filter_is_set(): void
    {
        $this->startQueryCollection();
        $this->deleteUsers([1, 2]);

        self::assertCount(0, $this->analyzer->analyze($this->stopQueryCollection()));
    }

    /**
     * @param list<int> $ids
     */
    private function deleteUsers(array $ids): void
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()->delete(User::class, 'u');
        if ([] !== $ids) {
            $queryBuilder->where('u.id IN (:ids)')->setParameter('ids', $ids);
        }

        $queryBuilder->getQuery()->execute();
    }
}
