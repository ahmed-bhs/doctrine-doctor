<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\EntityOnViewTest;

use Doctrine\ORM\Mapping as ORM;

/** Mapped on the ov_article_stat view, read-only as it should be. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ov_article_stat')]
class ArticleStat
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    public int $id = 0;

    #[ORM\Column(type: 'integer')]
    public int $total = 0;
}
