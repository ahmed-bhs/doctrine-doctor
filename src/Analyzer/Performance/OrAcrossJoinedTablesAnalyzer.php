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
use AhmedBhs\DoctrineDoctor\Analyzer\Concern\QueryFieldAccessorTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;

/**
 * Flags the "ugly OR": a WHERE whose OR branches filter different joined tables, such as
 * `s.user_id = ? OR u.id = ?`: the database can only test it on joined rows, so no index
 * on either table narrows the join first. Each branch belongs in its own IN subquery.
 */
class OrAcrossJoinedTablesAnalyzer implements AnalyzerInterface
{
    use QueryFieldAccessorTrait;

    private const string SUBQUERY = '(?)';

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly SqlStructureExtractor $sqlExtractor = new SqlStructureExtractor(),
        private readonly float $minExecutionTimeMs = 10.0,
        private readonly float $criticalExecutionTimeMs = 100.0,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seen = [];

                foreach ($queryDataCollection as $query) {
                    $sql = $this->extractSQL($query);
                    if ('' === $sql || !$this->sqlExtractor->isSelectQuery($sql) || !$this->sqlExtractor->hasJoin($sql)) {
                        continue;
                    }

                    $executionTime = $this->extractExecutionTime($query);
                    if ($executionTime < $this->minExecutionTimeMs) {
                        continue;
                    }

                    $branches = $this->findOrAcrossAliases($sql);
                    if (null === $branches) {
                        continue;
                    }

                    $key = md5($this->sqlExtractor->normalizeQuery($sql));
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;

                    yield $this->createIssue($this->tablesOf($sql, $branches), $sql, $query, $executionTime);
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Ugly OR Across Joined Tables Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects a WHERE whose OR branches filter different joined tables, which no index can apply before the join';
    }

    /**
     * The aliases of each OR branch, when one OR of the outer WHERE spans different tables.
     *
     * @return list<string>|null
     */
    private function findOrAcrossAliases(string $sql): ?array
    {
        $where = $this->outerWhere($this->maskSubqueries($this->maskLiterals($sql)));
        if (null === $where) {
            return null;
        }

        foreach ($this->splitTopLevel($where, 'AND') as $conjunct) {
            $branches = $this->splitTopLevel($this->unwrap($conjunct), 'OR');
            if (count($branches) < 2) {
                continue;
            }

            $aliasSets = [];
            foreach ($branches as $branch) {
                $aliases = $this->aliasesIn($branch);
                if ([] !== $aliases) {
                    $aliasSets[implode(',', $aliases)] = $aliases;
                }
            }

            if (count($aliasSets) >= 2) {
                return array_values(array_unique(array_merge(...array_values($aliasSets))));
            }
        }

        return null;
    }

    private function maskLiterals(string $sql): string
    {
        return (string) preg_replace("/'(?:''|\\\\.|[^'\\\\])*'/s", "''", $sql);
    }

    /**
     * Replaces every parenthesised SELECT by a placeholder, so only the outer query is read.
     */
    private function maskSubqueries(string $sql): string
    {
        while (1 === preg_match('/\(\s*SELECT\b/i', $sql, $match, PREG_OFFSET_CAPTURE)) {
            $start = $match[0][1];
            $depth = 0;
            $length = strlen($sql);
            for ($i = $start; $i < $length; ++$i) {
                if ('(' === $sql[$i]) {
                    ++$depth;
                } elseif (')' === $sql[$i] && 0 === --$depth) {
                    break;
                }
            }
            $sql = substr($sql, 0, $start) . self::SUBQUERY . substr($sql, $i + 1);
        }

        return $sql;
    }

    private function outerWhere(string $sql): ?string
    {
        if (1 !== preg_match('/\bWHERE\b(.*?)(?:\bGROUP\s+BY\b|\bHAVING\b|\bORDER\s+BY\b|\bLIMIT\b|\bOFFSET\b|\bFOR\s+UPDATE\b|$)/is', $sql, $match)) {
            return null;
        }

        return trim($match[1]);
    }

    /**
     * Splits on a boolean keyword outside parentheses; the AND of a BETWEEN is kept.
     *
     * @return list<string>
     */
    private function splitTopLevel(string $expression, string $keyword): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $tokens = preg_split('/(\(|\)|\b' . $keyword . '\b|\bBETWEEN\b)/i', $expression, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $inBetween = false;

        foreach ($tokens as $token) {
            $upper = strtoupper($token);
            if ('(' === $token) {
                ++$depth;
            } elseif (')' === $token) {
                --$depth;
            } elseif ('BETWEEN' === $upper) {
                $inBetween = true;
            } elseif ($keyword === $upper && 0 === $depth) {
                if ('AND' === $keyword && $inBetween) {
                    $inBetween = false;
                } else {
                    $parts[] = trim($current);
                    $current = '';
                    continue;
                }
            }
            $current .= $token;
        }
        $parts[] = trim($current);

        return array_values(array_filter($parts, static fn (string $part): bool => '' !== $part));
    }

    private function unwrap(string $expression): string
    {
        $expression = trim($expression);
        while (str_starts_with($expression, '(') && str_ends_with($expression, ')') && $this->closesAtEnd($expression)) {
            $expression = trim(substr($expression, 1, -1));
        }

        return $expression;
    }

    private function closesAtEnd(string $expression): bool
    {
        $depth = 0;
        $last = strlen($expression) - 1;
        for ($i = 0; $i <= $last; ++$i) {
            if ('(' === $expression[$i]) {
                ++$depth;
            } elseif (')' === $expression[$i] && 0 === --$depth && $i < $last) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function aliasesIn(string $branch): array
    {
        preg_match_all('/(?<![\w.])([a-zA-Z_]\w*)\.[a-zA-Z_]\w*/', $branch, $matches);
        $aliases = array_values(array_unique($matches[1]));
        sort($aliases);

        return $aliases;
    }

    /**
     * @param list<string> $aliases
     *
     * @return list<string>
     */
    private function tablesOf(string $sql, array $aliases): array
    {
        $tables = [];
        foreach ($this->sqlExtractor->extractAllTables($sql) as $table) {
            if (null !== $table['alias'] && in_array($table['alias'], $aliases, true)) {
                $tables[$table['alias']] = $table['table'];
            }
        }

        return array_values(array_unique(array_map(
            static fn (string $alias): string => $tables[$alias] ?? $alias,
            $aliases,
        )));
    }

    /**
     * @param list<string> $tables
     */
    private function createIssue(array $tables, string $sql, array|object $query, float $executionTime): PerformanceIssue
    {
        $tableList = implode(', ', $tables);
        $severity = $executionTime >= $this->criticalExecutionTimeMs ? Severity::critical() : Severity::warning();

        $issueData = new IssueData(
            type: IssueType::OR_ACROSS_JOINED_TABLES->value,
            title: sprintf('Ugly OR Across Joined Tables (%s)', $tableList),
            description: sprintf(
                'The WHERE combines with OR conditions on different joined tables (%s). '
                . 'The database can only test it once the rows are joined, so no index on these tables narrows the join first.',
                implode(', ', array_map(DescriptionHighlighter::code(...), $tables)),
            ),
            severity: $severity,
            suggestion: $this->createSuggestion($tables, $sql, $severity),
            queries: [$query], // @phpstan-ignore argument.type
            backtrace: $this->extractBacktrace($query),
        );

        return new PerformanceIssue($issueData->toArray());
    }

    /**
     * @param list<string> $tables
     */
    private function createSuggestion(array $tables, string $sql, Severity $severity): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/or_across_joined_tables',
            context: [
                'tables' => $tables,
                'original_query' => $sql,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: $severity,
                title: 'Move each OR branch into an IN subquery',
                tags: ['performance', 'join', 'or', 'subquery', 'index'],
            ),
        );
    }
}
