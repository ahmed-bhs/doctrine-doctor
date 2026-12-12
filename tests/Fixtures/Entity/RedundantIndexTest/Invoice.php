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
 * Three indexes that another one already provides, and three that are needed.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoice')]
#[ORM\Index(name: 'idx_customer', columns: ['customer_id'])]
#[ORM\Index(name: 'idx_customer_status', columns: ['customer_id', 'status'])]
#[ORM\Index(name: 'idx_number', fields: ['number'])]
#[ORM\Index(name: 'idx_id', columns: ['id'])]
#[ORM\Index(name: 'idx_status_created', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'idx_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_open_customer', columns: ['customer_id'], options: ['where' => "status = 'open'"])]
class Invoice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 20, unique: true)]
    private string $number = '';

    #[ORM\Column(name: 'customer_id', type: 'integer')]
    private int $customerId = 0;

    #[ORM\Column(type: 'string', length: 20)]
    private string $status = 'open';

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNumber(): string
    {
        return $this->number;
    }

    public function getCustomerId(): int
    {
        return $this->customerId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
