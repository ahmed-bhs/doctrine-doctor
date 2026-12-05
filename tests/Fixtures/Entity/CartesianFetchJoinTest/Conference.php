<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CartesianFetchJoinTest;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'cfj_conference')]
class Conference
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    /** @var Collection<int, Speaker> */
    #[ORM\ManyToMany(targetEntity: Speaker::class)]
    #[ORM\JoinTable(name: 'cfj_conference_speaker')]
    public Collection $speakers;

    /** @var Collection<int, Sponsor> */
    #[ORM\ManyToMany(targetEntity: Sponsor::class)]
    #[ORM\JoinTable(name: 'cfj_conference_sponsor')]
    public Collection $sponsors;

    public function __construct()
    {
        $this->speakers = new ArrayCollection();
        $this->sponsors = new ArrayCollection();
    }
}
