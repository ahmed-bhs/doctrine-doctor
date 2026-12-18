<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\TimestampNamingProject;

use Doctrine\ORM\Mapping as ORM;

/**
 * Timestamps named the way older code names them: creationDate, an untyped property,
 * a DateTimeInterface property hydrated as a mutable DateTime.
 */
#[ORM\Entity]
#[ORM\Table(name: 'tn_article')]
class Article
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /** @var \DateTime|null */
    #[ORM\Column(name: 'creationDate', type: 'datetime', nullable: true)]
    private $creationDate;

    #[ORM\Column(type: 'datetime')]
    private \DateTimeInterface $modificationDate;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $publishedAt;

    public function __construct()
    {
        $this->modificationDate = new \DateTime();
        $this->publishedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCreationDate(): ?\DateTime
    {
        return $this->creationDate;
    }

    public function getModificationDate(): \DateTimeInterface
    {
        return $this->modificationDate;
    }

    public function getPublishedAt(): \DateTimeImmutable
    {
        return $this->publishedAt;
    }
}
