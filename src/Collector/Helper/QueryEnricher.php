<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Collector\Helper;

use AhmedBhs\DoctrineDoctor\Collector\RowCount\RowCountRecorder;

/**
 * Adds to the profiler queries what the profiler does not record: the rows each SELECT
 * returned, and how many entities were hydrated from the tables it read.
 */
final readonly class QueryEnricher
{
    public function __construct(
        private ?RowCountRecorder $rowCounts,
    ) {
    }

    /**
     * @param array<mixed> $queries
     * @return array<mixed>
     */
    public function enrich(string $connection, array $queries): array
    {
        return $this->withHydratedEntities($this->withRowCounts($connection, $this->withoutOwnFrames($queries)));
    }

    /**
     * The row counter runs inside every query, so this bundle is in its trace. Installed outside vendor/ (symlink,
     * mount), it would pass for application code.
     * @param array<mixed> $queries
     * @return array<mixed>
     */
    private function withoutOwnFrames(array $queries): array
    {
        $ownCode = \dirname(__DIR__, 2) . \DIRECTORY_SEPARATOR;

        foreach ($queries as $index => $query) {
            if (is_array($query) && is_array($query['backtrace'] ?? null)) {
                $queries[$index]['backtrace'] = array_values(array_filter(
                    $query['backtrace'],
                    static fn (mixed $frame): bool => !is_array($frame) || !str_starts_with((string) ($frame['file'] ?? ''), $ownCode),
                ));
            }
        }

        return $queries;
    }

    /**
     * Adds the rows each SELECT returned, matched by SQL in execution order.
     * @param array<mixed> $queries
     * @return array<mixed>
     */
    private function withRowCounts(string $connection, array $queries): array
    {
        if (!$this->rowCounts instanceof RowCountRecorder) {
            return $queries;
        }

        $bySql = [];
        foreach ($this->rowCounts->entries($connection) as $entry) {
            $bySql[$entry->sql][] = $entry->rows;
        }

        foreach ($queries as $index => $query) {
            if (!is_array($query) || !is_string($query['sql'] ?? null) || isset($query['rowCount']) || [] === ($bySql[$query['sql']] ?? [])) {
                continue;
            }

            $queries[$index]['rowCount'] = array_shift($bySql[$query['sql']]);
        }

        return $queries;
    }

    /**
     * @param array<mixed> $queries
     * @return array<mixed>
     */
    private function withHydratedEntities(array $queries): array
    {
        if (!$this->rowCounts instanceof RowCountRecorder) {
            return $queries;
        }

        $hydratedByTable = $this->rowCounts->hydratedByTable();

        foreach ($queries as $index => $query) {
            if (!is_array($query) || !isset($query['rowCount']) || !is_string($query['sql'] ?? null)) {
                continue;
            }

            preg_match_all('/\b(?:FROM|JOIN)\s+`?(\w+)`?/i', $query['sql'], $tables);
            $queries[$index]['hydratedEntities'] = array_sum(array_map(
                static fn (string $table): int => $hydratedByTable[strtolower($table)] ?? 0,
                array_unique($tables[1]),
            ));
        }

        return $queries;
    }

    /**
     * True when at least one query carries a call stack, or when there is no query to tell:
     * doctrine.dbal.profiling_collect_backtrace is on.
     * @param array<mixed> $queries
     */
    public function backtracesCollected(array $queries): bool
    {
        if ([] === $queries) {
            return true;
        }
        return array_any($queries, fn ($query) => is_array($query) && is_array($query['backtrace'] ?? null) && [] !== $query['backtrace']);
    }
}
