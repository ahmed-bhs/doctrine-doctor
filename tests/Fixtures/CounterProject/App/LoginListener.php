<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\CounterProject\App;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class LoginListener
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function onFailure(Account $account): void
    {
        $account->setLoginFailure($account->getLoginFailure() + 1);
        $this->em->flush();
    }

    /**
     * @param list<Account> $accounts
     */
    public function shift(array $accounts): void
    {
        foreach ($accounts as $account) {
            $account->setLoginFailure($account->getLoginFailure() - 1);
        }
        $this->em->flush();
    }

    public function onLockedFailure(int $id): void
    {
        $account = $this->em->find(Account::class, $id, LockMode::PESSIMISTIC_WRITE);
        $account?->setLoginFailure($account->getLoginFailure() + 1);
        $this->em->flush();
    }

    public function rename(Account $account, string $suffix): void
    {
        $account->setName($account->getName() . $suffix);
    }

    public function copyFrom(Account $account, Account $other): void
    {
        $account->setLoginFailure($other->getLoginFailure() + 1);
    }

    public function reset(Account $account): void
    {
        $account->setLoginFailure(0);
    }
}
