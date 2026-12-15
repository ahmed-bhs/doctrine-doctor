<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\CountExistsProject\App;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

/**
 * Two ways to ask "is there one?" with a count (reported), and the answers
 * that need the number itself (left alone).
 */
final class SignupChecker
{
    public function __construct(
        private readonly EntityRepository $users,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function emailTaken(string $email): bool
    {
        return $this->users->count(['email' => $email]) > 0;
    }

    public function hasOpenOrders(int $customer): bool
    {
        $open = (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(o.id)')->from('Order', 'o')
            ->where('o.customer = :customer AND o.status = :open')
            ->getQuery()->getSingleScalarResult();

        return 0 !== (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(o.id)')->from('Order', 'o')
            ->where('o.customer = :customer')
            ->getQuery()->getSingleScalarResult() && $open > 1;
    }

    public function tooManyAttempts(string $ip): bool
    {
        return $this->users->count(['lastIp' => $ip]) > 5;
    }

    public function userCount(): int
    {
        return $this->users->count([]);
    }

    public function hasItems(\Countable $basket): bool
    {
        return $basket->count() > 0;
    }
}
