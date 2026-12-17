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

class CurrencyFilter
{
    public function apply(string $code, QueryBuilder $query): void
    {
        $other = clone $query;
        $other->join('o.ignored', 'x');
        $query->join('i.currency', 'cur');
    }
}
