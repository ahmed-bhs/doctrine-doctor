<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\QueryOrigin;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends EntityRepository<Invoice>
 */
class InvoiceRepository extends EntityRepository
{
    use CustomerJoin;

    public function openInvoices(): QueryBuilder
    {
        return $this->createQueryBuilder('i')
            ->leftJoin('i.lines', 'l');
    }

    public function fromTrait(): array
    {
        $qb = $this->createQueryBuilder('i');
        $this->withCustomer($qb);

        return $qb->getQuery()->getResult();
    }
}
