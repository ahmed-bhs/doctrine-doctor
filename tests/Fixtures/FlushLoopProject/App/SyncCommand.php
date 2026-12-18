<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\FlushLoopProject\App;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;

final class SyncCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
        parent::__construct('app:sync');
    }

    /**
     * @param iterable<object> $rows
     */
    public function syncAll(iterable $rows): void
    {
        foreach ($rows as $row) {
            $this->em->persist($row);
            $this->em->flush();
        }
    }

    /**
     * @param iterable<object> $rows
     */
    public function syncAndClear(iterable $rows): void
    {
        foreach ($rows as $row) {
            $this->em->persist($row);
            $this->em->flush();
            $this->em->clear();
        }
    }

    /**
     * @param iterable<object> $rows
     */
    public function syncInBatches(iterable $rows): void
    {
        foreach ($rows as $i => $row) {
            $this->em->persist($row);
            if (0 === $i % 100) {
                $this->em->flush();
            }
        }
        $this->em->flush();
    }
}
