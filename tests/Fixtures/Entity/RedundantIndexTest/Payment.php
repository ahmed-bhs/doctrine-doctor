<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\RedundantIndexTest;

use Doctrine\ORM\Mapping as ORM;

/**
 * A unique constraint and an index on the same columns: the unique one already
 * serves every lookup. The composite index starting with reference is unique
 * itself, so it stays.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment')]
#[ORM\UniqueConstraint(name: 'uniq_reference', columns: ['reference'])]
#[ORM\Index(name: 'idx_reference', columns: ['reference'])]
#[ORM\Index(name: 'idx_paid_amount', columns: ['paid_at', 'amount'])]
#[ORM\Index(name: 'idx_amount_paid', columns: ['amount', 'paid_at'])]
class Payment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 40)]
    private string $reference = '';

    #[ORM\Column(type: 'integer')]
    private int $amount = 0;

    #[ORM\Column(name: 'paid_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }
}
