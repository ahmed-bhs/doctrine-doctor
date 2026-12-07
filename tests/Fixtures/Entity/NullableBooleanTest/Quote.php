<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\NullableBooleanTest;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'nb_quote')]
class Quote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    /** null until the customer answers */
    #[ORM\Column(type: 'boolean', nullable: true)]
    public ?bool $accepted = null;

    #[ORM\Column(type: 'boolean')]
    public bool $archived = false;

    #[ORM\Column(type: 'string', nullable: true)]
    public ?string $note = null;
}
