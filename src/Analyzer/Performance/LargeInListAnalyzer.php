<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;

/**
 * Detects an IN list with thousands of values, what Doctrine writes for an
 * ArrayParameterType or a QueryBuilder `IN (:ids)` bound to a large array: one
 * placeholder per value. The statement grows with the list, the database plans
 * it again for each size, and a prepared statement holds at most 65,535
 * parameters on PostgreSQL and on MySQL and MariaDB native prepares: past that
 * the query fails.
 *
 * The list usually comes from a previous query: a subquery or a JOIN does the
 * same work in the database. Otherwise, the values are sent in chunks.
 */
class LargeInListAnalyzer implements AnalyzerInterface
{
    public const int PREPARED_STATEMENT_PARAMETER_LIMIT = 65535;

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly int $threshold = 1000,
        private readonly int $criticalThreshold = 10000,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                /** @var array<string, array{column: string, size: int, queries: list<QueryData>}> $groups */
                $groups = [];

                foreach ($queryDataCollection as $queryData) {
                    $largest = $this->largestInList($queryData->sql);
                    if (null === $largest || $largest['size'] < $this->threshold) {
                        continue;
                    }

                    // One issue per statement shape: the same lookup with lists of other sizes is the same finding.
                    $key = md5((string) preg_replace('/\bIN\s*\([^()]*\)/i', 'IN (...)', $queryData->sql));
                    $groups[$key] ??= ['column' => $largest['column'], 'size' => 0, 'queries' => []];
                    $groups[$key]['size'] = max($groups[$key]['size'], $largest['size']);
                    $groups[$key]['queries'][] = $queryData;
                }

                foreach ($groups as $group) {
                    yield $this->createIssue($group['column'], $group['size'], $group['queries']);
                }
            },
        );
    }

    /**
     * The longest list of values in an IN (...) of the statement. A subquery or
     * a function call in the parentheses is not a list of values.
     *
     * @return array{column: string, size: int}|null
     */
    private function largestInList(string $sql): ?array
    {
        if (false === stripos($sql, ' IN')) {
            return null;
        }

        // Commas inside string literals are not separators.
        $withoutStrings = (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", $sql);

        if (0 === preg_match_all('/([\w.`"\[\]]+)\s+(?:NOT\s+)?IN\s*\(([^()]*)\)/i', $withoutStrings, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $largest = null;
        foreach ($matches as $match) {
            if (1 === preg_match('/\bSELECT\b/i', $match[2]) || '' === trim($match[2])) {
                continue;
            }

            $size = substr_count($match[2], ',') + 1;
            if (null === $largest || $size > $largest['size']) {
                $largest = ['column' => trim($match[1], '`"[]'), 'size' => $size];
            }
        }

        return $largest;
    }

    /**
     * @param list<QueryData> $queries
     */
    private function createIssue(string $column, int $size, array $queries): PerformanceIssue
    {
        $severity = $size >= $this->criticalThreshold ? Severity::critical() : Severity::warning();

        $description = sprintf(
            Translator::format('An IN list on <code>%s</code> held %d values, one placeholder each. The statement grows with the list and is planned again for each size.'),
            htmlspecialchars($column, ENT_NOQUOTES),
            $size,
        );
        $description .= ' ' . sprintf(
            Translator::format('A prepared statement holds at most %d parameters on PostgreSQL and on MySQL or MariaDB native prepares: past that the query fails.'),
            self::PREPARED_STATEMENT_PARAMETER_LIMIT,
        );

        $issueData = new IssueData(
            type: IssueType::LARGE_IN_LIST->value,
            title: sprintf('Large IN List: %d Values on %s', $size, $column),
            description: $description,
            severity: $severity,
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/large_in_list',
                context: [
                    'column' => $column,
                    'size'   => $size,
                    'limit'  => self::PREPARED_STATEMENT_PARAMETER_LIMIT,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: $severity,
                    title: 'Let the database find the ids, or send them in chunks',
                    tags: ['performance', 'in-list', 'parameters', 'batch'],
                ),
            ),
            queries: $queries,
            backtrace: $queries[0]->backtrace,
        );

        return new PerformanceIssue($issueData->toArray());
    }
}
