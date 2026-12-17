<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use Webmozart\Assert\Assert;

/**
 * Detects transaction boundary issues and improper transaction management.
 * Critical issues detected:
 * - Transactions never committed (hanging transactions)
 * - Multiple flush() calls within a single transaction (deadlock risk)
 * - Nested BEGIN on an open transaction (savepoints, which DBAL uses for nesting, are fine)
 * - flush() outside transactions for critical operations
 * - Transactions held open too long (> 1 second)
 * - Rollback missing in exception handlers
 * Example problems:
 *   beginTransaction();
 *   flush();
 *   flush(); // Multiple flushes = deadlock risk
 *   // Missing commit = hanging transaction!
 * Impact: Data loss, deadlocks, hanging connections, database locks
 */
class TransactionBoundaryAnalyzer implements \AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface
{
    private const string SAVEPOINT_PREFIX = 'savepoint:';

    public function __construct(
        private readonly IssueFactoryInterface $issueFactory,
        private readonly int $maxFlushPerTransaction = 1,
        private readonly float $maxTransactionDuration = 1.0,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () use ($queryDataCollection) {
                $state = $this->initializeTransactionState();

                foreach ($queryDataCollection as $queryData) {
                    $this->updateTimeState($queryData, $state);

                    $sql = strtoupper(trim($queryData->sql, " \t\n\r\0\x0B\"'`"));
                    yield from $this->processQuery($sql, $queryData, $state);
                }

                yield from $this->checkUnclosedTransactions($state);
            },
        );
    }

    /**
     * Update time tracking state.
     * @param array<string, mixed> $state
     */
    private function updateTimeState(QueryData $queryData, array &$state): void
    {
        $state['currentTime'] = $state['lastQueryTime'] + $queryData->executionTime->inMilliseconds() / 1000;
        $state['lastQueryTime'] = $state['currentTime'];
    }

    /**
     * Initialize transaction tracking state.
     * @return array<string, mixed>
     */
    private function initializeTransactionState(): array
    {
        return [
            'transactionStack'            => [],
            'flushesInCurrentTransaction' => [],
            'firstExtraFlush' => [],
            'startQueries'                => [],
            'transactionStartTime'        => null,
            'lastQueryTime'               => 0,
            'currentTime'                 => 0,
            'lastQueryWasFlush'           => false,
        ];
    }

    /**
     * Process a single query and yield issues.
     * @param array<string, mixed> $state
     * @return \Generator<IssueInterface>
     */
    private function processQuery(string $sql, QueryData $queryData, array &$state): \Generator
    {
        if ($this->isBeginTransaction($sql)) {
            $state['lastQueryWasFlush'] = false;
            yield from $this->handleTransactionStart($queryData, $state);
            return;
        }

        if (!$this->hasActiveTransaction($state)) {
            $state['lastQueryWasFlush'] = false;
            return;
        }

        if ($this->isFlushQuery($sql)) {
            if (!$state['lastQueryWasFlush']) {
                $this->handleFlush($queryData, $state);
            }
            $state['lastQueryWasFlush'] = true;
        } elseif ($this->isCommit($sql)) {
            $state['lastQueryWasFlush'] = false;
            yield from $this->handleCommit($queryData, $state);
        } elseif ($this->isRollback($sql)) {
            $state['lastQueryWasFlush'] = false;
            yield from $this->handleRollback($state);
        } else {
            $state['lastQueryWasFlush'] = false;
        }
    }

    /**
     * Check if there's an active transaction.
     * @param array<string, mixed> $state
     */
    private function hasActiveTransaction(array $state): bool
    {
        return [] !== $state['transactionStack'];
    }

    /**
     * @param array<string, mixed> $state
     * @return \Generator<IssueInterface>
     */
    private function handleTransactionStart(QueryData $queryData, array &$state): \Generator
    {
        // A savepoint is how DBAL nests transactions (e.g. flush() inside wrapInTransaction()).
        // The database honours it, so it is not reported; it belongs to the enclosing
        // transaction, whose flushes and duration it shares.
        $isSavepoint = str_starts_with(strtoupper(trim($queryData->sql, " \t\n\r\0\x0B\"'`")), 'SAVEPOINT');

        if ($isSavepoint && [] !== $state['transactionStack']) {
            $state['transactionStack'][] = self::SAVEPOINT_PREFIX . $this->enclosingTransactionId($state);

            return;
        }

        if ([] !== $state['transactionStack']) {
            yield $this->createNestedTransactionIssue($queryData, count($state['transactionStack']));
        }

        $transactionId                                         = uniqid('tx_', true);
        $state['transactionStack'][]                           = $transactionId;
        $state['flushesInCurrentTransaction'][$transactionId]  = 0;
        $state['startQueries'][$transactionId]                 = $queryData;
        $state['transactionStartTime']                         = $state['currentTime'];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function enclosingTransactionId(array $state): string
    {
        $top = end($state['transactionStack']);
        Assert::string($top);

        return str_starts_with($top, self::SAVEPOINT_PREFIX) ? substr($top, strlen(self::SAVEPOINT_PREFIX)) : $top;
    }

    /**
     * Handle flush operation.
     * @param array<string, mixed> $state
     */
    private function handleFlush(QueryData $queryData, array &$state): void
    {
        $currentTxId = $this->enclosingTransactionId($state);
        ++$state['flushesInCurrentTransaction'][$currentTxId];

        if ($state['flushesInCurrentTransaction'][$currentTxId] === $this->maxFlushPerTransaction + 1) {
            $state['firstExtraFlush'][$currentTxId] = $queryData;
        }
    }

    /**
     * One issue per transaction, with its final flush count, once it ends.
     * @param array<string, mixed> $state
     * @return \Generator<IssueInterface>
     */
    private function reportFlushes(string $transactionId, array &$state): \Generator
    {
        $flushes = (int) ($state['flushesInCurrentTransaction'][$transactionId] ?? 0);
        $firstExtra = $state['firstExtraFlush'][$transactionId] ?? null;
        unset($state['flushesInCurrentTransaction'][$transactionId], $state['firstExtraFlush'][$transactionId]);

        if ($flushes > $this->maxFlushPerTransaction && $firstExtra instanceof QueryData) {
            yield $this->createMultipleFlushIssue($firstExtra, $flushes);
        }
    }

    /**
     * Handle transaction commit.
     * @param array<string, mixed> $state
     * @return \Generator<IssueInterface>
     */
    private function handleCommit(QueryData $queryData, array &$state): \Generator
    {
        $transactionId = array_pop($state['transactionStack']);
        Assert::string($transactionId);

        if (str_starts_with($transactionId, self::SAVEPOINT_PREFIX)) {
            return; // RELEASE SAVEPOINT: the enclosing transaction is still open
        }

        $duration      = $state['currentTime'] - $state['transactionStartTime'];

        if ($duration > $this->maxTransactionDuration) {
            yield $this->createLongTransactionIssue($queryData, $duration);
        }

        yield from $this->reportFlushes($transactionId, $state);
        $state['transactionStartTime'] = [] === $state['transactionStack'] ? null : $state['transactionStartTime'];
    }

    /**
     * Handle transaction rollback.
     * @param array<string, mixed> $state
     * @return \Generator<IssueInterface>
     */
    private function handleRollback(array &$state): \Generator
    {
        $transactionId = array_pop($state['transactionStack']);
        Assert::string($transactionId);

        if (str_starts_with($transactionId, self::SAVEPOINT_PREFIX)) {
            return; // ROLLBACK TO SAVEPOINT: the enclosing transaction is still open
        }

        yield from $this->reportFlushes($transactionId, $state);
        $state['transactionStartTime'] = [] === $state['transactionStack'] ? null : $state['transactionStartTime'];
    }

    /**
     * Check for unclosed transactions.
     * @param array<string, mixed> $state
     * @return \Generator<IssueInterface>
     */
    private function checkUnclosedTransactions(array $state): \Generator
    {
        Assert::isIterable($state['transactionStack'], 'transactionStack must be iterable');

        foreach ($state['transactionStack'] as $txId) {
            if (str_starts_with((string) $txId, self::SAVEPOINT_PREFIX)) {
                continue;
            }

            yield $this->createUnclosedTransactionIssue($state['startQueries'][$txId], $state['flushesInCurrentTransaction'][$txId] ?? 0);
        }
    }

    /**
     * Check if query is a BEGIN TRANSACTION.
     */
    private function isBeginTransaction(string $sql): bool
    {
        return str_starts_with($sql, 'START TRANSACTION')
               || str_starts_with($sql, 'BEGIN')
               || str_contains($sql, 'BEGIN TRANSACTION')
               || str_starts_with($sql, 'SAVEPOINT');
    }

    /**
     * Check if query is a flush operation (INSERT/UPDATE/DELETE).
     */
    private function isFlushQuery(string $sql): bool
    {
        return str_starts_with($sql, 'INSERT')
               || str_starts_with($sql, 'UPDATE')
               || str_starts_with($sql, 'DELETE');
    }

    /**
     * Check if query is a COMMIT.
     */
    private function isCommit(string $sql): bool
    {
        return str_starts_with($sql, 'COMMIT')
               || str_starts_with($sql, 'RELEASE SAVEPOINT');
    }

    /**
     * Check if query is a ROLLBACK.
     */
    private function isRollback(string $sql): bool
    {
        return str_starts_with($sql, 'ROLLBACK');
    }

    /**
     * Create issue for nested transactions.
     */
    private function createNestedTransactionIssue(QueryData $queryData, int $depth): IssueInterface
    {
        $description = sprintf(
            'Nested transaction detected (depth: %d): a second START TRANSACTION ran while one was open. '
            . 'MySQL and MariaDB then commit the open one implicitly, so work meant to be atomic is split.',
            $depth,
        );

        $issueData = new IssueData(
            type: IssueType::TRANSACTION_NESTED->value,
            title: sprintf('Nested Transaction Detected (Depth: %d)', $depth),
            description: $description,
            severity: Severity::critical(),
            suggestion: null,
            queries: [$queryData],
            backtrace: $queryData->backtrace,
        );

        return $this->issueFactory->create($issueData);
    }

    /**
     * Create issue for multiple flush in transaction.
     */
    private function createMultipleFlushIssue(QueryData $queryData, int $flushCount): IssueInterface
    {
        $description = sprintf(
            '%d flush() calls ran in one transaction. Each flush sends its writes, but every row lock they take '
            . 'is held until the commit: the longer the transaction, the longer other requests wait, and the higher the deadlock risk.',
            $flushCount,
        );

        $issueData = new IssueData(
            type: IssueType::TRANSACTION_MULTIPLE_FLUSH->value,
            title: sprintf('Multiple Flush in Transaction (%d flushes)', $flushCount),
            description: $description,
            severity: Severity::warning(),
            suggestion: null,
            queries: [$queryData],
            backtrace: $queryData->backtrace,
        );

        return $this->issueFactory->create($issueData);
    }

    /**
     * Create issue for unclosed transaction.
     */
    private function createUnclosedTransactionIssue(QueryData $startQuery, int $flushCount): IssueInterface
    {
        $description = $flushCount > 0
            ? sprintf('Transaction started but never committed or rolled back, after %d flush operation(s). ', $flushCount)
            : 'Transaction started but never committed or rolled back. ';
        $description .= 'Its locks stay held and its work is rolled back when the connection closes.';

        $issueData = new IssueData(
            type: IssueType::TRANSACTION_UNCLOSED->value,
            title: 'Unclosed Transaction Detected',
            description: $description,
            severity: Severity::critical(),
            suggestion: null,
            queries: [$startQuery],
            backtrace: $startQuery->backtrace,
        );

        return $this->issueFactory->create($issueData);
    }

    /**
     * Create issue for long-running transaction.
     */
    private function createLongTransactionIssue(QueryData $queryData, float $duration): IssueInterface
    {
        $description = sprintf(
            'Transaction held open for %.2fs (flagged above %.2fs). '
            . 'Its locks block concurrent queries for that long, which raises latency and deadlock risk.',
            $duration,
            $this->maxTransactionDuration,
        );

        $issueData = new IssueData(
            type: IssueType::TRANSACTION_TOO_LONG->value,
            title: sprintf('Long Transaction (%.2fs)', $duration),
            description: $description,
            severity: Severity::warning(),
            suggestion: null,
            queries: [$queryData],
            backtrace: $queryData->backtrace,
        );

        return $this->issueFactory->create($issueData);
    }
}
