<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\QueryOrigin;

use Doctrine\ORM\EntityManagerInterface;

class InvoiceExport
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceRepository $invoices,
        private readonly CurrencyFilter $currencies,
        private readonly QueryRunner $runner,
    ) {
    }

    public function fromInjectedRepository(): array
    {
        $qb = $this->invoices->openInvoices();
        $this->currencies->apply('EUR', $qb);

        return $qb->getQuery()->getArrayResult();
    }

    public function fromEntityManager(): array
    {
        $repository = $this->em->getRepository(Invoice::class);

        return $repository->openInvoices()->getQuery()->getSingleResult();
    }

    public function passedToRunner(): array
    {
        $qb = $this->em->createQueryBuilder()
            ->join('i.payments', 'p');

        return $this->runner->run('export', $qb);
    }

    public function inClosure(): array
    {
        $qb = $this->em->createQueryBuilder()
            ->join('i.seller', 's');

        return array_map(function (int $page) use ($qb): mixed {
            return $qb->setFirstResult($page)->getQuery()->getOneOrNullResult();
        }, [0, 1]);
    }
}
