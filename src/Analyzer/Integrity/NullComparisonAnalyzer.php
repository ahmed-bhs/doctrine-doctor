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
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;

/**
 * Detects incorrect NULL comparisons using = or != operators.
 * In SQL, comparing to NULL with = or != does not work as expected.
 * You must use IS NULL or IS NOT NULL.
 * Example:
 * BAD:
 *   WHERE bonus = NULL       -- Always returns no rows!
 *   WHERE bonus != NULL      -- Always returns no rows!
 * GOOD:
 *   WHERE bonus IS NULL
 *   WHERE bonus IS NOT NULL
 */
class NullComparisonAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    use QueryFieldAccessorTrait;

    /**
     * Pattern to detect incorrect NULL comparisons.
     * Matches: = NULL, != NULL, <> NULL
     */
    private const string NULL_COMPARISON_PATTERN = '/(\w+(?:\.\w+)?)\s*(=|!=|<>)\s*NULL\b/i';

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly IssueFactoryInterface $issueFactory,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seenComparisons = [];

                foreach ($queryDataCollection as $query) {
                    $sql = $this->extractSQL($query);
                    if ('' === $sql) {
                        continue;
                    }

                    if ('0' === $sql) {
                        continue;
                    }

                    $cleaned = $this->stripStringLiterals($this->removeSqlComments($sql));
                    $assignments = $this->updateSetClauseRange($cleaned);
                    $fieldsTestedForNull = $this->fieldsTestedWithIsNull($cleaned);

                    if (preg_match_all(self::NULL_COMPARISON_PATTERN, $cleaned, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) >= 1) {
                        foreach ($matches as $match) {
                            $fullMatch = $match[0][0];
                            $field     = $match[1][0];
                            $operator  = $match[2][0];

                            if ($this->isNotAComparisonBug($field, $operator, $match[0][1], $assignments, $fieldsTestedForNull)) {
                                continue;
                            }

                            $key = $field . $operator . 'NULL';
                            if (isset($seenComparisons[$key])) {
                                continue;
                            }

                            $seenComparisons[$key] = true;

                            yield $this->createNullComparisonIssue($field, $operator, $fullMatch, $query);
                        }
                    }

                    foreach ($this->comparisonsBoundToNull($cleaned, $this->extractParams($query)) as [$field, $operator, $fullMatch, $offset]) {
                        if ($this->isNotAComparisonBug($field, $operator, $offset, $assignments, $fieldsTestedForNull)) {
                            continue;
                        }

                        $key = $field . $operator . 'NULL';
                        if (isset($seenComparisons[$key])) {
                            continue;
                        }

                        $seenComparisons[$key] = true;

                        yield $this->createNullComparisonIssue($field, $operator, $fullMatch . ' (bound to NULL)', $query);
                    }
                }
            },
        );
    }

    public function getName(): string
    {
        return 'NULL Comparison Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects incorrect NULL comparisons using = or != operators instead of IS NULL / IS NOT NULL';
    }

    /**
     * Extract SQL from query data.
     */
    private function removeSqlComments(string $sql): string
    {
        $sql = preg_replace('/--.*$/m', '', $sql) ?? $sql;

        $sql = preg_replace('/\/\*.*?\*\//s', '', $sql) ?? $sql;

        return $sql;
    }

    private function stripStringLiterals(string $sql): string
    {
        return preg_replace("/('[^']*'|\"[^\"]*\")/", "'__STR__'", $sql) ?? $sql;
    }

    /**
     * "col = ?" comparisons whose positional parameter is NULL, as Doctrine produces for
     * ->andWhere('s.shippedAt = :value')->setParameter('value', null).
     *
     * @param array<mixed> $params
     * @return list<array{0: string, 1: string, 2: string, 3: int}>
     */
    private function comparisonsBoundToNull(string $sql, array $params): array
    {
        if ([] === $params || !\in_array(null, $params, true)) {
            return [];
        }

        $params = array_values($params);
        preg_match_all('/\?/', $sql, $placeholders, PREG_OFFSET_CAPTURE);
        $positions = array_column($placeholders[0], 1);

        preg_match_all('/(\w+(?:\.\w+)?)\s*(=|!=|<>)\s*(\?)/', $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($matches as $match) {
            $index = array_search($match[3][1], $positions, true);
            if (false !== $index && \array_key_exists($index, $params) && null === $params[$index]) {
                $found[] = [$match[1][0], $match[2][0], $match[0][0], $match[0][1]];
            }
        }

        return $found;
    }

    /**
     * "col = NULL" in the SET of an UPDATE assigns NULL, and "col = NULL" next to
     * "col IS NULL" (col IS NULL OR col = :value) leaves the NULL case to the IS NULL branch.
     *
     * @param array{0: int, 1: int}|null $assignments
     * @param array<string, true>        $fieldsTestedForNull
     */
    private function isNotAComparisonBug(string $field, string $operator, int $offset, ?array $assignments, array $fieldsTestedForNull): bool
    {
        if (null !== $assignments && $offset >= $assignments[0] && $offset < $assignments[1]) {
            return true;
        }

        return '=' === $operator && isset($fieldsTestedForNull[strtolower($field)]);
    }

    /**
     * Offsets of the SET clause of an UPDATE, from SET to WHERE (or the end).
     *
     * @return array{0: int, 1: int}|null
     */
    private function updateSetClauseRange(string $sql): ?array
    {
        if (1 !== preg_match('/^\s*UPDATE\b.*?\bSET\b/is', $sql, $set, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $start = $set[0][1] + \strlen($set[0][0]);
        $end = 1 === preg_match('/\bWHERE\b/i', $sql, $where, PREG_OFFSET_CAPTURE, $start) ? $where[0][1] : \strlen($sql);

        return [$start, $end];
    }

    /**
     * @return array<string, true>
     */
    private function fieldsTestedWithIsNull(string $sql): array
    {
        preg_match_all('/(\w+(?:\.\w+)?)\s+IS\s+NULL\b/i', $sql, $matches);

        return array_fill_keys(array_map(strtolower(...), $matches[1]), true);
    }

    /**
     * @return array<mixed>
     */
    private function extractParams(array|object $query): array
    {
        $params = \is_array($query) ? ($query['params'] ?? []) : ($query->params ?? []);

        return \is_array($params) ? $params : [];
    }

    /**
     * Create issue for incorrect NULL comparison.
     */
    private function createNullComparisonIssue(
        string $field,
        string $operator,
        string $fullMatch,
        array|object $query,
    ): IntegrityIssue {
        $backtrace     = $this->extractBacktrace($query);
        $correctSyntax = $this->getCorrectSyntax($field, $operator);

        $issueData = new IssueData(
            type: IssueType::INTEGRITY_INCORRECT_NULL_COMPARISON->value,
            title: 'Incorrect NULL Comparison',
            // Translated here: a quoted SQL value such as "= ? (bound to NULL)" would split the sentence later.
            description: sprintf(
                Translator::format('The query uses <code>%s</code>, which SQL never evaluates to true (only <code>%s</code> tests for NULL). The condition matches no rows, whatever the data.'),
                htmlspecialchars($fullMatch, ENT_NOQUOTES),
                htmlspecialchars($correctSyntax, ENT_NOQUOTES),
            ),
            severity: Severity::critical(),
            suggestion: $this->createNullComparisonSuggestion($field, $operator, $fullMatch, $correctSyntax),
            queries: [$query], // @phpstan-ignore argument.type
            backtrace: $backtrace,
        );

        /** @var IntegrityIssue $issue */
        $issue = $this->issueFactory->createFromArray($issueData->toArray());
        return $issue;
    }

    /**
     * Get the correct NULL comparison syntax.
     */
    private function getCorrectSyntax(string $field, string $operator): string
    {
        if ('=' === $operator) {
            return sprintf('%s IS NULL', $field);
        }

        return sprintf('%s IS NOT NULL', $field);
    }

    /**
     * Extract backtrace from query data.
     * @return array<int, array<string, mixed>>|null
     */

    /**
     * Create suggestion for fixing NULL comparison.
     */
    private function createNullComparisonSuggestion(
        string $field,
        string $operator,
        string $fullMatch,
        string $correctSyntax,
    ): mixed {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/null_comparison',
            context: [
                'incorrect' => $fullMatch,
                'correct'   => $correctSyntax,
                'field'     => $field,
                'operator'  => $operator,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::critical(),
                title: 'Use IS NULL / IS NOT NULL for NULL comparisons',
                tags: ['sql', 'null', 'comparison', 'logic-error'],
            ),
        );
    }
}
