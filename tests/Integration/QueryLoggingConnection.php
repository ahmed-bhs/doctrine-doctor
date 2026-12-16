<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Connection wrapper to intercept and log SQL queries. Works with DBAL 3 and 4.
 */
class QueryLoggingConnection extends AbstractConnectionMiddleware
{
    public function __construct(
        DriverConnection $driverConnection,
        private readonly SimpleQueryLogger $simpleQueryLogger,
    ) {
        parent::__construct($driverConnection);
    }

    public function prepare(string $sql): Statement
    {
        return new QueryLoggingStatement(parent::prepare($sql), $sql, $this->simpleQueryLogger);
    }

    public function query(string $sql): Result
    {
        $this->simpleQueryLogger->log($sql);

        return parent::query($sql);
    }

    public function exec(string $sql): int
    {
        $this->simpleQueryLogger->log($sql);
        $result = parent::exec($sql);

        return is_int($result) ? $result : 0;
    }

    public function beginTransaction(): void
    {
        $this->simpleQueryLogger->log('BEGIN TRANSACTION');
        parent::beginTransaction();
    }

    public function commit(): void
    {
        $this->simpleQueryLogger->log('COMMIT');
        parent::commit();
    }

    public function rollBack(): void
    {
        $this->simpleQueryLogger->log('ROLLBACK');
        parent::rollBack();
    }
}
