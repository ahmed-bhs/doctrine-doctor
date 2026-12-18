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

final class TagController
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<object> $tags
     */
    public function save(array $tags): void
    {
        foreach ($tags as $tag) {
            $this->em->persist($tag);
            $this->em->flush();
        }
    }
}
