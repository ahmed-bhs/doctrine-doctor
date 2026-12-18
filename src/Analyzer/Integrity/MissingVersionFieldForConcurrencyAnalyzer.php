<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Analyzer\Concern\ShortClassNameTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;

class MissingVersionFieldForConcurrencyAnalyzer implements AnalyzerInterface
{
    use ShortClassNameTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
    ) {
    }

    public function analyze(QueryDataCollection $queryDataCollection): IssueCollection
    {
        return IssueCollection::fromGenerator(function () use ($queryDataCollection) {
            try {
                $tableMap = $this->buildTableMap();
                $concurrentTables = $this->detectConcurrentTables($queryDataCollection);

                foreach ($concurrentTables as $tableName) {
                    $metadata = $tableMap[$tableName] ?? null;
                    if (null === $metadata) {
                        continue;
                    }

                    if ($metadata->isVersioned) {
                        continue;
                    }

                    yield $this->createIssue(
                        $metadata->getName(),
                        $this->writesOf($metadata->getTableName(), $queryDataCollection),
                        \in_array($tableName, $this->getTransactionUpdateTables($queryDataCollection), true),
                    );
                }
            } catch (\Throwable $exception) {
                CaughtExceptions::record($exception);
                // Swallow exceptions to avoid breaking the profiler
            }
        });
    }

    private function buildTableMap(): array
    {
        $metadataFactory = $this->entityManager->getMetadataFactory();
        $allMetadata = $metadataFactory->getAllMetadata();

        $tableMap = [];
        foreach ($allMetadata as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                continue;
            }

            $tableName = $metadata->getTableName();
            $tableMap[$tableName] = $metadata;
        }

        return $tableMap;
    }

    private function detectConcurrentTables(QueryDataCollection $queryDataCollection): array
    {
        $forUpdateTables = $this->getForUpdateTables($queryDataCollection);
        $highFrequencyTables = $this->getHighFrequencyUpdateTables($queryDataCollection);
        $transactionUpdateTables = $this->getTransactionUpdateTables($queryDataCollection);

        return array_unique(array_merge($forUpdateTables, $highFrequencyTables, $transactionUpdateTables));
    }

    private function getForUpdateTables(QueryDataCollection $queryDataCollection): array
    {
        $tables = [];
        foreach ($queryDataCollection->matchingSql('FOR UPDATE') as $queryData) {
            $table = $this->extractTableFromForUpdate($queryData->sql);
            if (null !== $table) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    private function getHighFrequencyUpdateTables(QueryDataCollection $queryDataCollection): array
    {
        $tables = [];
        $updates = $queryDataCollection->onlyUpdates();

        $updatesByTable = [];
        foreach ($updates as $queryData) {
            $sql = $queryData->sql;
            $tableName = $this->extractTableFromUpdate($sql);
            if (null !== $tableName) {
                $updatesByTable[$tableName] = ($updatesByTable[$tableName] ?? 0) + 1;
            }
        }

        foreach ($updatesByTable as $tableName => $count) {
            if ($count >= 2) {
                $tables[] = $tableName;
            }
        }

        return $tables;
    }

    private function getTransactionUpdateTables(QueryDataCollection $queryDataCollection): array
    {
        $hasExplicitTransaction = false;
        foreach ($queryDataCollection->matchingSql('START TRANSACTION') as $_) {
            $hasExplicitTransaction = true;
            break;
        }

        if (!$hasExplicitTransaction) {
            foreach ($queryDataCollection->matchingSql('BEGIN') as $_) {
                $hasExplicitTransaction = true;
                break;
            }
        }

        if (!$hasExplicitTransaction) {
            return [];
        }

        $tables = [];
        foreach ($queryDataCollection->onlyUpdates() as $queryData) {
            $sql = $queryData->sql;
            $tableName = $this->extractTableFromUpdate($sql);
            if (null !== $tableName) {
                $tables[] = $tableName;
            }
        }

        return $tables;
    }

    private function extractTableFromForUpdate(string $sql): ?string
    {
        return false !== stripos($sql, 'FOR UPDATE') && 1 === preg_match('/FROM\s+(\w+)/i', $sql, $matches) ? $matches[1] : null;
    }

    private function extractTableFromUpdate(string $sql): ?string
    {
        if (preg_match('/UPDATE\s+(\w+)\s+SET/i', $sql, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * The UPDATE and SELECT ... FOR UPDATE queries on the table.
     *
     * @return list<QueryData>
     */
    private function writesOf(string $table, QueryDataCollection $queryDataCollection): array
    {
        $writes = [];
        foreach ($queryDataCollection as $queryData) {
            if ($table === $this->extractTableFromUpdate($queryData->sql) || $table === $this->extractTableFromForUpdate($queryData->sql)) {
                $writes[] = $queryData;
            }
        }

        return $writes;
    }

    /**
     * The columns the UPDATEs set, in the order they first appear.
     *
     * @param list<QueryData> $writes
     * @return list<string>
     */
    private function writtenColumns(array $writes): array
    {
        $columns = [];
        foreach ($writes as $write) {
            if (1 !== preg_match('/\bSET\s+(.+?)\s+WHERE\b/is', $write->sql, $set)) {
                continue;
            }
            foreach (explode(',', $set[1]) as $assignment) {
                $column = trim(explode('=', $assignment)[0], " `\"\t\n");
                $columns[] = substr($column, (int) strrpos('.' . $column, '.'));
            }
        }

        return array_values(array_unique(array_filter($columns, static fn (string $column): bool => '' !== $column)));
    }

    /**
     * @param list<QueryData> $queries
     */
    private function createIssue(string $entityClass, array $queries, bool $inTransaction): IntegrityIssue
    {
        $shortClassName = $this->shortClassName($entityClass);
        $columns = implode(', ', $this->writtenColumns($queries));
        $updates = count(array_filter($queries, fn (QueryData $query): bool => null !== $this->extractTableFromUpdate($query->sql)));

        $why = match (true) {
            $updates >= 2 => sprintf('<code>%s</code> is updated %d times in this request (%s), and has no #[ORM\Version] field.', htmlspecialchars($shortClassName, ENT_NOQUOTES), $updates, $columns),
            $inTransaction && $updates > 0 => sprintf('<code>%s</code> is updated inside an explicit transaction (%s), and has no #[ORM\Version] field.', htmlspecialchars($shortClassName, ENT_NOQUOTES), $columns),
            default => sprintf('<code>%s</code> is locked with SELECT FOR UPDATE, and has no #[ORM\Version] field.', htmlspecialchars($shortClassName, ENT_NOQUOTES)),
        };

        return new IntegrityIssue(new IssueData(
            type: IssueType::MISSING_VERSION_FIELD_FOR_CONCURRENCY->value,
            title: '' === $columns ? sprintf('Lost Update Risk on %s', $shortClassName) : sprintf('Lost Update Risk on %s: %s', $shortClassName, $columns),
            description: $why . ' A request that read it before these writes and saves it after them overwrites them without any error (lost update).',
            severity: Severity::warning(),
            queries: $queries,
            // The code that writes the entity: where a concurrent request can overwrite it.
            backtrace: $queries[0]->backtrace ?? null,
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/missing_version_field_for_concurrency',
                context: [
                    'entity_class' => $entityClass,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'Add #[ORM\Version] field for optimistic locking',
                    tags: ['concurrency', 'locking', 'integrity'],
                ),
            ),
        )->toArray());
    }
}
