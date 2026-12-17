<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Fixtures\QueryOrigin;

use Doctrine\ORM\QueryBuilder;

class QueryRunner
{
    public function run(string $label, QueryBuilder $query): array
    {
        return $query->getQuery()->getResult();
    }
}
