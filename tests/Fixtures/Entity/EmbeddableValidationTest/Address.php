<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\EmbeddableValidationTest;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final class Address
{
    // Never throw here: the city is free text.
    public function __construct(
        #[ORM\Column(type: 'string', length: 100)]
        public readonly string $city,
    ) {
    }
}
