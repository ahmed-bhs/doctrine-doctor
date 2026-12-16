<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * Statement wrapper to log query execution with parameters.
 */
class QueryLoggingStatement extends AbstractStatementMiddleware
{
    /**
     * Bound values and types, keyed like Symfony's profiler: positional parameters from 0.
     * @var array<int|string, mixed>
     */
    private array $params = [];

    /**
     * @var array<int|string, ParameterType>
     */
    private array $types = [];

    public function __construct(
        Statement $wrappedStatement,
        private readonly string $sql,
        private readonly SimpleQueryLogger $simpleQueryLogger,
    ) {
        parent::__construct($wrappedStatement);
    }

    /**
     * Untyped parameters keep the signature compatible with DBAL 3 and 4.
     *
     * @param int|string $param
     * @param mixed      $value
     */
    public function bindValue($param, $value, $type = ParameterType::STRING): void
    {
        parent::bindValue($param, $value, $type);

        $index                = \is_int($param) ? $param - 1 : $param;
        $this->params[$index] = $value;
        $this->types[$index]  = $type;
    }

    /**
     * DBAL 3 declares execute($params = null); its Connection never passes them, so they are not forwarded.
     *
     * @param array<int|string, mixed>|null $params
     */
    public function execute($params = null): Result
    {
        // Log the SQL query when it's executed
        $this->simpleQueryLogger->log($this->sql, $this->params, $this->types);

        return parent::execute();
    }
}
