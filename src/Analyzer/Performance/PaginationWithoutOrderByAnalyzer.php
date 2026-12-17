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
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\PaginatorQueryDetector;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;

class PaginationWithoutOrderByAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    use QueryFieldAccessorTrait;

    public function __construct(
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly SqlStructureExtractor $sqlExtractor = new SqlStructureExtractor(),
        private readonly PaginatorQueryDetector $paginatorQueryDetector = new PaginatorQueryDetector(),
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

                    $hasLimit = $this->sqlExtractor->hasLimit($sql);
                    $hasOffset = $this->sqlExtractor->hasOffset($sql);

                    if (!$hasLimit && !$hasOffset) {
                        continue;
                    }

                    // Doctrine's Paginator moves the DQL ORDER BY into a derived table
                    // and limits the outer query: the order is defined there.
                    if ($this->sqlExtractor->hasOrderBy($sql) || $this->paginatorQueryDetector->hasOrderedPaginatorSubquery($sql)) {
                        continue;
                    }

                    if ($this->returnsSingleRow($sql) || $this->isUniqueEntityLookup($query)) {
                        continue;
                    }

                    $key = md5($this->sqlExtractor->normalizeQuery($sql));
                    if (isset($seenIssues[$key])) {
                        continue;
                    }

                    $seenIssues[$key] = true;

                    yield $this->createIssue($sql, $hasOffset, $query);
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Pagination Without ORDER BY Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects LIMIT/OFFSET pagination without ORDER BY, leading to unstable, non-deterministic page results';
    }

    /**
     * LIMIT 1 (or LIMIT 0, 1) is a single-row fetch -- ordering does not matter for correctness.
     */
    private function returnsSingleRow(string $sql): bool
    {
        return 1 === $this->sqlExtractor->getLimitValue($sql);
    }

    /**
     * Symfony's UniqueEntity validator looks for any other row with the same values: the rows it gets do not matter.
     */
    private function isUniqueEntityLookup(array|object $query): bool
    {
        $backtrace = \is_array($query) ? ($query['backtrace'] ?? null) : ($query->backtrace ?? null);

        return \is_array($backtrace) && array_any(
            $backtrace,
            static fn ($frame): bool => \is_array($frame) && \Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntityValidator::class === ($frame['class'] ?? null),
        );
    }

    private function createIssue(string $sql, bool $hasOffset, array|object $query): PerformanceIssue
    {
        $severity = $hasOffset ? Severity::warning() : Severity::info();

        $description = sprintf(
            'The query uses %s without ORDER BY, so the database returns rows in no guaranteed order. ' .
            'The same page can change between runs, and consecutive pages can repeat or skip rows.',
            $hasOffset ? 'LIMIT/OFFSET pagination' : 'LIMIT',
        );

        $issueData = new IssueData(
            type: 'pagination_without_order_by',
            title: 'Pagination Without ORDER BY',
            description: $description,
            severity: $severity,
            suggestion: $this->createSuggestion($sql),
            queries: [$query], // @phpstan-ignore argument.type
            backtrace: $this->extractBacktrace($query),
        );

        return new PerformanceIssue($issueData->toArray());
    }

    private function createSuggestion(string $sql): mixed
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Performance/pagination_without_order_by',
            context: [
                'original_query' => $sql,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::performance(),
                severity: Severity::warning(),
                title: 'Add a deterministic ORDER BY to paginated queries',
                tags: ['performance', 'pagination', 'order-by', 'correctness'],
            ),
        );
    }
}
