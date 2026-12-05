<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CursorPaginationTest;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'cp_log_entry')]
#[ORM\UniqueConstraint(name: 'uniq_channel_sequence', columns: ['channel', 'sequence'])]
class LogEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', length: 64, unique: true)]
    public string $reference = '';

    #[ORM\Column(type: 'string', length: 32)]
    public string $channel = '';

    #[ORM\Column(type: 'integer')]
    public int $sequence = 0;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }
}
