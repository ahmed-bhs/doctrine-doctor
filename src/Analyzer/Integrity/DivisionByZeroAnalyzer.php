<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\QueryFieldAccessorTrait;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\SecurityIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;

/**
 * Detects division operations that could result in division by zero errors.
 * Common issues:
 * 1. Direct division without zero check: revenue / quantity
 * 2. Division in SELECT without NULLIF or CASE
 * 3. Division in WHERE/HAVING clauses
 * Example:
 * BAD:
 *   SELECT revenue / quantity FROM sales;
 *   -- If quantity = 0, database error!
 * GOOD:
 *   SELECT revenue / NULLIF(quantity, 0) FROM sales;
 *   -- Returns NULL instead of error
 */
class DivisionByZeroAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    use QueryFieldAccessorTrait;

    /**
     * Pattern to detect division operations in SQL/DQL.
     * Matches: field1 / field2, expression / field, etc.
     */
    private const string DIVISION_PATTERN = '/(\w+(?:\.\w+)?)\s*\/\s*(\w+(?:\.\w+)?)/';

    /**
     * A COUNT() or SUM() divisor. It is 0 when no row matches, while an aggregate dividend is then NULL, and
     * NULL / 0 is NULL: only a dividend that is not an aggregate can divide by zero.
     */
    private const string AGGREGATE_DIVISOR_PATTERN = '/((?:\b\w+\s*\([^()]*\))|\b\w+(?:\.\w+)?)\s*\/\s*((?:COUNT|SUM)\s*\([^()]*\))/i';

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seenDivisions = [];

                foreach ($queryDataCollection as $query) {
                    $sql = $this->extractSQL($query);
                    if ('' === $sql) {
                        continue;
                    }

                    if ('0' === $sql) {
                        continue;
                    }

                    foreach ($this->unguardedAggregateDivisions($sql) as [$dividend, $divisor, $fullMatch]) {
                        $key = $dividend . '/' . $divisor;
                        if (!isset($seenDivisions[$key])) {
                            $seenDivisions[$key] = true;

                            yield $this->createDivisionByZeroIssue($dividend, $divisor, $fullMatch, $query);
                        }
                    }

                    if (preg_match_all(self::DIVISION_PATTERN, $sql, $matches, PREG_SET_ORDER) >= 1) {
                        foreach ($matches as $match) {
                            $fullMatch = $match[0];
                            $dividend  = $match[1];
                            $divisor   = $match[2];

                            $key = $dividend . '/' . $divisor;
                            if (isset($seenDivisions[$key])) {
                                continue;
                            }

                            // COUNT() and SUM() divisors are judged with their dividend above.
                            if (\in_array(strtoupper($divisor), ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
                                continue;
                            }

                            if ($this->isNonZeroConstant($divisor)) {
                                $seenDivisions[$key] = true;
                                continue;
                            }

                            if ($this->isDivisionProtected($sql, $divisor)) {
                                continue;
                            }

                            $seenDivisions[$key] = true;

                            yield $this->createDivisionByZeroIssue($dividend, $divisor, $fullMatch, $query);
                        }
                    }
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Division By Zero Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects division operations that could result in division by zero errors';
    }

    /**
     * Extract SQL from query data.
     */
    private function isDivisionProtected(string $sql, string $divisor): bool
    {
        if (in_array(strtoupper($divisor), ['NULLIF', 'COALESCE'], true)) {
            return true;
        }

        $quotedDivisor = preg_quote($divisor, '/');

        if (1 === preg_match('/NULLIF\s*\(\s*' . $quotedDivisor . '\s*,\s*0\s*\)/i', $sql)) {
            return true;
        }

        if (1 === preg_match('/CASE\s+WHEN\s+' . $quotedDivisor . '\s*(?:!=|<>|>)\s*0/i', $sql)) {
            return true;
        }

        if (1 === preg_match('/CASE\s+WHEN\s+' . $quotedDivisor . '\s*=\s*0\s+THEN\s/i', $sql)) {
            return true;
        }

        return false;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function unguardedAggregateDivisions(string $sql): array
    {
        preg_match_all(self::AGGREGATE_DIVISOR_PATTERN, $sql, $matches, PREG_SET_ORDER);
        $found = [];
        foreach ($matches as [$fullMatch, $dividend, $divisor]) {
            if (1 === preg_match('/^(?:SUM|AVG|MIN|MAX|NULLIF|COALESCE)\s*\(/i', $dividend) || $this->isDivisionProtected($sql, $divisor)) {
                continue;
            }
            if (1 === preg_match('/NULLIF\s*\(\s*' . preg_quote($divisor, '/') . '/i', $sql)) {
                continue;
            }
            $found[] = [$dividend, $divisor, $fullMatch];
        }

        return $found;
    }

    /**
     * Check if divisor is a non-zero constant.
     */
    private function isNonZeroConstant(string $divisor): bool
    {
        // Check if it's a number
        if (is_numeric($divisor)) {
            return 0.0 !== (float) $divisor;
        }

        return false;
    }

    /**
     * Create issue for potential division by zero.
     */
    private function createDivisionByZeroIssue(
        string $dividend,
        string $divisor,
        string $fullMatch,
        array|object $query,
    ): SecurityIssue {
        $backtrace = $this->extractBacktrace($query);

        $issueData = new IssueData(
            type: 'division_by_zero',
            title: 'Possible Division by Zero',
            description: sprintf(
                'The query divides <code>%s</code> with no NULLIF or CASE guard on <code>%s</code>. ' .
                'When <code>%s</code> is zero, the database raises an error or returns NULL, depending on the platform and SQL mode.',
                htmlspecialchars($fullMatch, ENT_QUOTES),
                htmlspecialchars($divisor, ENT_QUOTES),
                htmlspecialchars($divisor, ENT_QUOTES),
            ),
            severity: Severity::critical(),
            suggestion: $this->createDivisionByZeroSuggestion($dividend, $divisor, $fullMatch),
            queries: [$query], // @phpstan-ignore argument.type
            backtrace: $backtrace,
        );

        return new SecurityIssue($issueData->toArray());
    }

    /**
     * Extract backtrace from query data.
     * @return array<int, array<string, mixed>>|null
     */

    /**
     * Create suggestion for fixing division by zero.
     */
    private function createDivisionByZeroSuggestion(string $dividend, string $divisor, string $fullMatch): mixed
    {
        $safeDivision = sprintf('%s / NULLIF(%s, 0)', $dividend, $divisor);

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/division_by_zero',
            context: [
                'unsafe_division' => $fullMatch,
                'safe_division'   => $safeDivision,
                'dividend'        => $dividend,
                'divisor'         => $divisor,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::security(),
                severity: Severity::critical(),
                title: 'Use NULLIF to prevent division by zero',
                tags: ['security', 'division-by-zero', 'sql-error'],
            ),
        );
    }
}
