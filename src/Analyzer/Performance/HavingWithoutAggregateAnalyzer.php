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
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlParserCache;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use PhpMyAdmin\SqlParser\Components\Condition;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;

/**
 * Detects a HAVING condition that tests no aggregate, such as
 * `GROUP BY p.category HAVING p.category = ?`. HAVING runs after the rows are
 * grouped: the database reads and groups every row, then drops groups. The same
 * condition in WHERE drops the rows first, with an index.
 *
 * Only a condition on grouped columns moves without changing the result, and
 * only when the HAVING has no OR: those are the ones reported. A condition on a
 * select alias (`HAVING total > 10`) is an aggregate and is left alone.
 */
class HavingWithoutAggregateAnalyzer implements AnalyzerInterface
{
    private const string AGGREGATE = '/\b(?:COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT|STRING_AGG|ARRAY_AGG|JSON_ARRAYAGG|JSON_OBJECTAGG|BIT_AND|BIT_OR|BIT_XOR|BOOL_AND|BOOL_OR|EVERY|STDDEV\w*|VARIANCE|VAR_\w+)\s*\(/i';

    private const string QUALIFIED_COLUMN = '/\b(\w+)\.(\w+)\b/';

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
                /** @var array<string, array{conditions: list<string>, queries: list<QueryData>}> $groups */
                $groups = [];

                foreach ($queryDataCollection as $queryData) {
                    if (false === stripos($queryData->sql, 'HAVING')) {
                        continue;
                    }

                    $conditions = $this->movableConditions($queryData->sql);
                    if ([] === $conditions) {
                        continue;
                    }

                    $key = md5($queryData->sql);
                    $groups[$key] ??= ['conditions' => $conditions, 'queries' => []];
                    $groups[$key]['queries'][] = $queryData;
                }

                foreach ($groups as $group) {
                    yield $this->createIssue($group['conditions'], $group['queries']);
                }
            },
        );
    }

    /**
     * @return list<string>
     */
    private function movableConditions(string $sql): array
    {
        try {
            $statement = SqlParserCache::parse($sql)->statements[0] ?? null;
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return [];
        }

        if (!$statement instanceof SelectStatement || [] === ($statement->having ?? []) || [] === ($statement->group ?? [])) {
            return [];
        }

        $grouped = [];
        foreach ($statement->group ?? [] as $groupKeyword) {
            $grouped[] = strtolower(trim((string) $groupKeyword->expr));
        }

        $movable = [];
        foreach ($statement->having ?? [] as $condition) {
            if (!$condition instanceof Condition) {
                continue;
            }

            if ($condition->isOperator) {
                // An OR ties the condition to the aggregate next to it: moving one side changes the result.
                if ('AND' !== strtoupper(trim($condition->expr))) {
                    return [];
                }

                continue;
            }

            $expression = trim($condition->expr);
            if ($this->onGroupedColumnsOnly($expression, $grouped)) {
                $movable[] = $expression;
            }
        }

        return $movable;
    }

    /**
     * @param list<string> $grouped
     */
    private function onGroupedColumnsOnly(string $expression, array $grouped): bool
    {
        if (1 === preg_match(self::AGGREGATE, $expression) || 1 === preg_match('/\bSELECT\b/i', $expression)) {
            return false;
        }

        if (0 === preg_match_all(self::QUALIFIED_COLUMN, $expression, $matches, PREG_SET_ORDER)) {
            return false;
        }

        foreach ($matches as $match) {
            if (!in_array(strtolower($match[0]), $grouped, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string>    $conditions
     * @param list<QueryData> $queries
     */
    private function createIssue(array $conditions, array $queries): PerformanceIssue
    {
        $issueData = new IssueData(
            type: IssueType::HAVING_WITHOUT_AGGREGATE->value,
            title: sprintf('HAVING Without Aggregate: %s', $conditions[0]),
            description: sprintf(
                Translator::format('HAVING <code>%s</code> tests no aggregate. HAVING runs after grouping, so every row is read and grouped before the condition drops groups; in WHERE it drops the rows first, with an index.'),
                htmlspecialchars(implode(' AND ', $conditions), ENT_NOQUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/having_without_aggregate',
                context: ['conditions' => $conditions, 'sql' => $queries[0]->sql],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::warning(),
                    title: 'Move the condition from HAVING to WHERE',
                    tags: ['performance', 'having', 'group-by'],
                ),
            ),
            queries: $queries,
            backtrace: $queries[0]->backtrace,
        );

        return new PerformanceIssue($issueData->toArray());
    }
}
