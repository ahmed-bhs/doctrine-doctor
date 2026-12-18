<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\QueryFieldAccessorTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;

class NotInSubqueryAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    use QueryFieldAccessorTrait;

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly SqlStructureExtractor $sqlExtractor = new SqlStructureExtractor(),
        private readonly ?Connection $connection = null,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $seenIssues = [];

                foreach ($queryDataCollection as $query) {
                    $sql = $this->extractSQL($query);
                    if ('' === $sql || '0' === $sql) {
                        continue;
                    }

                    if (!$this->sqlExtractor->isSelectQuery($sql)) {
                        continue;
                    }

                    $column = $this->extractNotInSubqueryColumn($sql);
                    if (null === $column || $this->subqueryNeverYieldsNull($sql)) {
                        continue;
                    }

                    $key = md5($this->sqlExtractor->normalizeQuery($sql));
                    if (isset($seenIssues[$key])) {
                        continue;
                    }

                    $seenIssues[$key] = true;

                    yield $this->createIssue($column, $sql, $query);
                }
            },
        );
    }

    public function getName(): string
    {
        return 'NOT IN Subquery Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects NOT IN (SELECT ...) patterns that silently return no rows when the subquery yields any NULL value';
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */

    /**
     * Detect pattern `<column> NOT IN ( SELECT ... )`. Returns the column reference or null.
     */
    private function extractNotInSubqueryColumn(string $sql): ?string
    {
        $pattern = '/([a-zA-Z_][\w]*(?:\.[a-zA-Z_][\w]*)?)\s+NOT\s+IN\s*\(\s*SELECT\b/i';
        if (1 !== preg_match($pattern, $sql, $matches)) {
            return null;
        }

        return $matches[1];
    }

    /**
     * The subquery selects a NOT NULL column of its own FROM table (a primary key most of the
     * time): it cannot yield NULL. A column of a joined table can, through a LEFT JOIN.
     */
    private function subqueryNeverYieldsNull(string $sql): bool
    {
        if (null === $this->connection) {
            return false;
        }

        $pattern = '/\bNOT\s+IN\s*\(\s*SELECT\s+(?:DISTINCT\s+)?(\w+)\.(\w+)\s+FROM\s+`?(\w+)`?(?:\s+(?:AS\s+)?(\w+))?/i';
        if (1 !== preg_match($pattern, $sql, $matches)) {
            return false;
        }

        [, $qualifier, $column, $table] = $matches;
        $alias = $matches[4] ?? '';

        if (0 !== strcasecmp($qualifier, '' !== $alias ? $alias : $table)) {
            return false;
        }

        try {
            $tableColumn = $this->connection->createSchemaManager()->listTableColumns($table)[strtolower($column)] ?? null;

            return null !== $tableColumn && $tableColumn->getNotnull();
        } catch (DbalException $exception) {
            CaughtExceptions::record($exception);
            // Unknown schema: the issue is kept.
            return false;
        }
    }

    private function createIssue(string $column, string $sql, array|object $query): PerformanceIssue
    {
        $description = sprintf(
            'The query filters on <code>%s NOT IN (SELECT ...)</code>. As soon as the subquery returns one NULL, the predicate ' .
            'is UNKNOWN for every row and the query silently returns zero rows.',
            htmlspecialchars($column, ENT_NOQUOTES),
        );

        $issueData = new IssueData(
            type: 'not_in_subquery',
            title: sprintf('NOT IN Subquery on %s (NULL Pitfall)', $column),
            description: $description,
            severity: Severity::warning(),
            suggestion: $this->createSuggestion($column, $sql),
            queries: [$query], // @phpstan-ignore argument.type
            backtrace: $this->extractBacktrace($query),
        );

        return new PerformanceIssue($issueData->toArray());
    }

    private function createSuggestion(string $column, string $sql): mixed
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/not_in_subquery',
            context: [
                'column' => $column,
                'original_query' => $sql,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::warning(),
                title: 'Replace NOT IN (SELECT ...) with NOT EXISTS',
                tags: ['performance', 'correctness', 'null-handling', 'subquery'],
            ),
        );
    }
}
