<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\FetchJoinCode;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlNormalizationCache;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;

class EagerLoadingAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    public function __construct(
        private readonly IssueFactoryInterface $issueFactory,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        /**
         * @readonly
         * Threshold adjusted to 7 to avoid overlap with JoinOptimizationAnalyzer (which handles 4-6 JOINs)
         */
        private readonly int $joinThreshold = 7,
        /**
         * @readonly
         * Critical threshold for truly excessive eager loading (cartesian product risk)
         */
        private readonly int $criticalJoinThreshold = 10,
        private readonly ?FetchJoinCode $fetchJoinCode = null,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        //  Article pattern: Use generator instead of array
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seenPatterns = [];

                foreach ($queryDataCollection as $queryData) {
                    $normalized = SqlNormalizationCache::normalize($queryData->sql);
                    if (isset($seenPatterns[$normalized])) {
                        continue;
                    }

                    $joinCount = $this->countJoins($queryData->sql);

                    if ($joinCount >= $this->joinThreshold) {
                        $seenPatterns[$normalized] = true;

                        $issueData = new IssueData(
                            type: IssueType::EAGER_LOADING->value,
                            title: sprintf('Excessive Eager Loading: %d JOINs', $joinCount),
                            description: DescriptionHighlighter::highlight(
                                'The query has {count} JOINs (flagged from {threshold}). '
                                . 'Each joined collection multiplies the rows returned, and dev data rarely shows what this costs in production.',
                                [
                                    'count' => $joinCount,
                                    'threshold' => $this->joinThreshold,
                                ],
                            ),
                            severity: $joinCount > $this->criticalJoinThreshold ? Severity::critical() : Severity::warning(),
                            suggestion: $this->generateSuggestion($joinCount, $queryData->sql),
                            queries: [$queryData],
                            backtrace: $queryData->backtrace,
                        );

                        yield $this->issueFactory->create($issueData);
                    }
                }
            },
        );
    }

    /**
     * The joined tables the SELECT loads: a join that only filters loads nothing.
     */
    private function countJoins(string $sql): int
    {
        preg_match_all('/\bJOIN\s+(\w+)(?:\s+(?:AS\s+)?(?!ON\b|USING\b|WHERE\b|INNER\b|LEFT\b|RIGHT\b|CROSS\b|JOIN\b|FULL\b|NATURAL\b|STRAIGHT_JOIN\b)(\w+))?/i', $this->stripSubqueries($sql), $joins, PREG_SET_ORDER);
        $extractor = new SqlStructureExtractor();

        return count(array_filter($joins, static fn (array $join): bool => $extractor->selectLoads($sql, ($join[2] ?? '') ?: $join[1])));
    }

    private function stripSubqueries(string $sql): string
    {
        $result = '';
        $depth = 0;
        $inSubquery = false;
        $subqueryDepth = 0;
        $len = strlen($sql);

        for ($i = 0; $i < $len; ++$i) {
            $char = $sql[$i];

            if ('(' === $char) {
                if (!$inSubquery) {
                    $remaining = substr($sql, $i + 1, 20);
                    if (1 === preg_match('/^\s*SELECT\b/i', $remaining)) {
                        $inSubquery = true;
                        $subqueryDepth = $depth;
                        ++$depth;
                        continue;
                    }
                }
                ++$depth;
            } elseif (')' === $char) {
                --$depth;
                if ($inSubquery && $depth === $subqueryDepth) {
                    $inSubquery = false;
                    continue;
                }
            }

            if (!$inSubquery) {
                $result .= $char;
            }
        }

        return $result;
    }

    private function generateSuggestion(int $joinCount, string $sql): SuggestionInterface
    {
        $suggestions = [
            '// Join only what the page shows',
            '$orders = $repository->createQueryBuilder(\'o\')',
            '    ->leftJoin(\'o.customer\', \'c\')->addSelect(\'c\')',
            '    ->getQuery()->getResult();',
            '',
            '// Or read only the columns it needs',
            'SELECT NEW App\\Dto\\OrderRow(o.id, o.number, c.email) FROM App\\Entity\\Order o JOIN o.customer c',
        ];

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/query_optimization',
            context: [
                'code' => $this->fetchJoinCode?->withoutCollections($sql) ?? implode("\n", $suggestions),
                'optimization' => sprintf(
                    '%d JOINs in one query often means more data is fetched than the page uses.',
                    $joinCount,
                ),
                'execution_time' => 0.0,
                'threshold' => $this->joinThreshold,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::info(),
                title: sprintf('Slow Query: %.2fms', 0.0),
                tags: ['performance', 'query', 'optimization'],
            ),
        );
    }
}
