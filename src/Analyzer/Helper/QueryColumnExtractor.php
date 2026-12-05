<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Helper;

use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;

/**
 * Extracts column names from SQL queries for index suggestions.
 * Handles WHERE, JOIN, and ORDER BY clauses.
 *
 * Migration from regex to SQL Parser:
 * - Replaced 3 regex patterns with SqlStructureExtractor methods
 * - More robust parsing (handles subqueries, complex SQL)
 * - Avoids false positives from SQL keywords
 */
final readonly class QueryColumnExtractor
{
    public function __construct(
        private SqlStructureExtractor $sqlExtractor = new SqlStructureExtractor(),
    ) {
    }

    /**
     * Extract columns from query that could benefit from indexing.
     * @return array<string>
     */
    public function extractColumns(string $sql, string $targetTable): array
    {
        $columns = [];

        // Extract columns from different parts of the query
        $columns = array_merge($columns, $this->extractWhereColumns($sql));
        $columns = array_merge($columns, $this->extractJoinColumns($sql));

        // The filtered columns narrow the rows first, then the ORDER BY columns give them in order:
        // an index led by the sort column would read the table in that order and filter row by row.
        $columns = array_merge($columns, $this->extractOrderByColumns($sql));

        // Remove duplicates and limit to 3 columns
        return array_map(
            fn (string $column): string => $this->asWrittenIn($sql, $column),
            array_slice($this->removeDuplicateColumns($columns), 0, 3),
        );
    }

    /**
     * The parser lowercases some names: a camelCase column such as createdAt keeps its SQL spelling.
     */
    private function asWrittenIn(string $sql, string $column): string
    {
        return 1 === preg_match('/(?<![\w$])(' . preg_quote($column, '/') . ')(?!\w)/i', $sql, $match) ? $match[1] : $column;
    }

    /**
     * Extract columns from WHERE clause.
     * Uses SQL Parser instead of regex for robust extraction.
     * @return array<string>
     */
    private function extractWhereColumns(string $sql): array
    {
        $columns = $this->sqlExtractor->extractWhereColumns($sql);

        // Filter table-specific columns if needed
        // Note: SqlStructureExtractor extracts all columns without table prefix
        // The regex used to optionally match table prefix, so we do the same
        return $this->filterSqlKeywords($columns);
    }

    /**
     * Extract columns from JOIN ON conditions.
     * Uses SQL Parser instead of regex for robust extraction.
     * @return array<string>
     */
    private function extractJoinColumns(string $sql): array
    {
        $columns = $this->sqlExtractor->extractJoinColumns($sql);

        return $this->filterSqlKeywords($columns);
    }

    /**
     * Extract columns from ORDER BY clause.
     * Uses SQL Parser instead of regex for robust extraction.
     * @return array<string>
     */
    private function extractOrderByColumns(string $sql): array
    {
        $columns = $this->sqlExtractor->extractOrderByColumnNames($sql);

        return $this->filterSqlKeywords($columns);
    }

    /**
     * Filter out SQL keywords from column names.
     * @param array<string> $columns
     * @return array<string>
     */
    private function filterSqlKeywords(array $columns): array
    {
        $sqlKeywords = [
            'WHERE', 'AND', 'OR', 'SELECT', 'FROM', 'JOIN', 'ON', 'ORDER', 'BY',
            'ASC', 'DESC', 'LIKE', 'IN', 'IS', 'NULL', 'NOT', 'INNER', 'LEFT',
            'RIGHT', 'OUTER', 'GROUP', 'HAVING', 'LIMIT', 'OFFSET', 'AS', 'CASE',
            'WHEN', 'THEN', 'ELSE', 'END', 'DISTINCT', 'ALL', 'BETWEEN', 'EXISTS',
        ];

        $filtered = [];

        foreach ($columns as $column) {
            if (!in_array(strtoupper($column), $sqlKeywords, true)) {
                $filtered[] = $column;
            }
        }

        return $filtered;
    }

    /**
     * Remove duplicate columns while preserving order.
     * @param array<string> $columns
     * @return array<string>
     */
    private function removeDuplicateColumns(array $columns): array
    {
        $unique = [];

        foreach ($columns as $column) {
            if (!in_array(strtolower($column), array_map(strtolower(...), $unique), true)) {
                $unique[] = $column;
            }
        }

        return $unique;
    }
}
