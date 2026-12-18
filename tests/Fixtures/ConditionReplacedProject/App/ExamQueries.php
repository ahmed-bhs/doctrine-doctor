<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace App;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

final class ExamQueries
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function replacedInTheChain(int $protocol): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder();

        return $qb
            ->select('count(e.id)')
            ->from('App\Exam', 'e')
            ->where('e.enabled = 1')
            ->join('e.protocol', 'p')
            ->where('p.id = :protocol')
            ->setParameter('protocol', $protocol);
    }

    public function replacedByTheNextStatement(): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->from('App\Exam', 'e');
        $qb->where('e.enabled = 1');
        $qb->where('e.urgent = 1');

        return $qb;
    }

    public function havingReplaced(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->from('App\Exam', 'e')
            ->groupBy('e.patient')
            ->having('COUNT(e) > 1')
            ->having('MAX(e.date) > :since');
    }

    public function addedConditions(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->from('App\Exam', 'e')
            ->where('e.enabled = 1')
            ->andWhere('e.urgent = 1')
            ->orWhere('e.priority = 1');
    }

    public function oneConditionPerBranch(bool $supervisor): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->from('App\Exam', 'e');
        if ($supervisor) {
            $qb->where('e.group = :user');
        } else {
            $qb->where('e.owner = :user');
        }

        return $qb;
    }

    public function aNewBuilderStartsOver(): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->from('App\Exam', 'e');
        $qb->where('e.enabled = 1');
        $qb = $this->em->createQueryBuilder()->from('App\Report', 'r');
        $qb->where('r.signed = 1');

        return $qb;
    }

    public function resetBeforeReplacing(): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->from('App\Exam', 'e')->where('e.enabled = 1');
        $qb->resetDQLPart('where')->where('e.urgent = 1');

        return $qb;
    }
}
