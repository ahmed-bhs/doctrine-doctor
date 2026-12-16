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
 * Detects ORDER BY RAND() (MySQL, MariaDB) or RANDOM() (PostgreSQL, SQLite):
 * the database computes a random value for every row that matches, sorts them
 * all, then keeps the first few. The cost grows with the table, whatever the
 * LIMIT. In DQL it comes from a RAND function such as beberlei/doctrineextensions.
 */
class OrderByRandomAnalyzer implements AnalyzerInterface
{
    private const string ORDER_BY_RANDOM = '/\bORDER\s+BY\s+(?:[^;]*?,\s*)?(RAND|RANDOM)\s*\(\s*\)/i';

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
                /** @var array<string, array{function: string, queries: list<QueryData>}> $groups */
                $groups = [];

                foreach ($queryDataCollection as $queryData) {
                    if (1 !== preg_match(self::ORDER_BY_RANDOM, $queryData->sql, $match)) {
                        continue;
                    }

                    $key = md5($queryData->sql);
                    $groups[$key] ??= ['function' => strtoupper($match[1]), 'queries' => []];
                    $groups[$key]['queries'][] = $queryData;
                }

                foreach ($groups as $group) {
                    yield $this->createIssue($group['function'], $group['queries']);
                }
            },
        );
    }

    /**
     * @param list<QueryData> $queries
     */
    private function createIssue(string $function, array $queries): PerformanceIssue
    {
        $table = 1 === preg_match('/\bFROM\s+[`"]?(\w+)/i', $queries[0]->sql, $match) ? $match[1] : '?';

        $issueData = new IssueData(
            type: IssueType::ORDER_BY_RANDOM->value,
            title: sprintf('ORDER BY %s(): %s', $function, $table),
            description: sprintf(
                Translator::format('ORDER BY <code>%s()</code> on <code>%s</code> gives every matching row a random value and sorts them all before keeping the first few. The cost grows with the table, whatever the LIMIT.'),
                htmlspecialchars($function, ENT_NOQUOTES),
                htmlspecialchars($table, ENT_NOQUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/order_by_random',
                context: ['function' => $function, 'table' => $table],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::warning(),
                    title: 'Pick random rows without sorting the whole table',
                    tags: ['performance', 'order-by', 'random'],
                ),
            ),
            queries: $queries,
            backtrace: $queries[0]->backtrace,
        );

        return new PerformanceIssue($issueData->toArray());
    }
}
