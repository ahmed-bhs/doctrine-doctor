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
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Flags an UPDATE or DELETE run outside the unit of work (DQL bulk query or native SQL) on the table of entities the
 * same request already hydrated: `SELECT ... FROM product`, then `UPDATE product SET stock = 0 WHERE ...`. The identity
 * map keeps the loaded objects with their old values, so the rest of the request reads stale data, and a later flush
 * can write those old values back.
 *
 * The unit of work writes one row at a time by its identifier (and version), so a write whose WHERE is only that is
 * left alone. shortcut: a DQL bulk UPDATE by id looks the same and is missed, a tracker of entity ids would catch it.
 */
class BulkWriteOnLoadedEntitiesAnalyzer implements AnalyzerInterface
{
    /** @var array<string, ClassMetadata<object>>|null */
    private ?array $metadataByTable = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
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
                /** @var array<string, QueryData> $loadedBy table (lowercase) => first SELECT that hydrated it */
                $loadedBy = [];
                $seen = [];

                foreach ($queryDataCollection as $query) {
                    $sql = ltrim($query->sql);

                    if (1 === preg_match('/^SELECT\b/i', $sql)) {
                        foreach ($this->hydratedTables($sql) as $table) {
                            $loadedBy[$table] ??= $query;
                        }
                        continue;
                    }

                    $table = $this->writtenTable($sql);
                    if (null === $table || !isset($loadedBy[$table]) || $this->comesFromGedmoTree($query)) {
                        continue;
                    }

                    $metadata = $this->metadataFor($table);
                    if (null === $metadata || $this->isUnitOfWorkWrite($sql, $metadata)) {
                        continue;
                    }

                    if (isset($seen[$table])) {
                        continue;
                    }
                    $seen[$table] = true;

                    yield $this->createIssue($metadata, $loadedBy[$table], $query);
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Bulk Write On Loaded Entities Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects a bulk UPDATE or DELETE on a table whose entities the request already loaded, which leaves them stale in the identity map';
    }

    /**
     * Tables whose columns the SELECT returns under a result alias (`p0_.name AS name_1`), the shape of a hydration.
     *
     * @return list<string>
     */
    private function hydratedTables(string $sql): array
    {
        if (1 !== preg_match('/^SELECT\b(.*?)\bFROM\b/is', $sql, $select)
            || 0 === preg_match_all('/\b(\w+)\.\w+\s+AS\s+\w+/i', $select[1], $columns)) {
            return [];
        }

        preg_match_all('/\b(?:FROM|JOIN)\s+`?(\w+)`?\s+(?:AS\s+)?`?(\w+)`?/i', $sql, $tables, PREG_SET_ORDER);
        $tableOf = [];
        foreach ($tables as [, $table, $alias]) {
            $tableOf[strtolower($alias)] = strtolower($table);
        }

        $hydrated = [];
        foreach (array_unique(array_map(strtolower(...), $columns[1])) as $alias) {
            if (isset($tableOf[$alias])) {
                $hydrated[] = $tableOf[$alias];
            }
        }

        return array_values(array_unique($hydrated));
    }

    /**
     * Gedmo Tree shifts the left/right bounds in bulk, then updates the nodes it already loaded itself.
     */
    private function comesFromGedmoTree(QueryData $query): bool
    {
        return array_any($query->backtrace ?? [], fn ($frame) => \is_array($frame) && str_starts_with((string) ($frame['class'] ?? ''), 'Gedmo\\Tree\\'));
    }

    private function writtenTable(string $sql): ?string
    {
        return 1 === preg_match('/^(?:UPDATE|DELETE\s+FROM)\s+`?(\w+)`?/i', $sql, $match) ? strtolower($match[1]) : null;
    }

    /**
     * The WHERE only compares the identifier (and version) columns with a value, as the unit of work does.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function isUnitOfWorkWrite(string $sql, ClassMetadata $metadata): bool
    {
        if (1 !== preg_match('/\bWHERE\b(.*)$/is', $sql, $where)) {
            return false;
        }

        $keys = array_map(strtolower(...), $metadata->getIdentifierColumnNames());
        if ($metadata->isVersioned && null !== $metadata->versionField) {
            $keys[] = strtolower($metadata->getColumnName($metadata->versionField));
        }

        return array_all(
            preg_split('/\bAND\b/i', $where[1]) ?: [],
            static fn (string $condition): bool => 1 === preg_match('/^\s*(?:\w+\.)?`?(\w+)`?\s*=\s*(?:\?|:\w+|\$\d+|\'[^\']*\'|-?\d+)\s*$/', $condition, $match)
                && \in_array(strtolower($match[1]), $keys, true),
        );
    }

    /**
     * @return ClassMetadata<object>|null
     */
    private function metadataFor(string $table): ?ClassMetadata
    {
        if (null === $this->metadataByTable) {
            $this->metadataByTable = [];
            try {
                foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
                    if (!$metadata->isMappedSuperclass && !$metadata->isEmbeddedClass) {
                        $this->metadataByTable[strtolower($metadata->getTableName())] ??= $metadata;
                    }
                }
            } catch (\Throwable $exception) {
                CaughtExceptions::record($exception);
                // No metadata: nothing to compare the writes with.
            }
        }

        return $this->metadataByTable[$table] ?? null;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function createIssue(ClassMetadata $metadata, QueryData $select, QueryData $write): IntegrityIssue
    {
        $table = $metadata->getTableName();
        $isDelete = 1 === preg_match('/^\s*DELETE\b/i', $write->sql);

        $issueData = new IssueData(
            type: IssueType::BULK_WRITE_ON_LOADED_ENTITIES->value,
            title: sprintf('Bulk %s on Loaded Entities: %s', $isDelete ? 'DELETE' : 'UPDATE', $table),
            description: sprintf(
                'The request loaded <code>%s</code> entities from <code>%s</code>, then ran an %s on <code>%s</code> outside the unit of work. '
                . 'The identity map does not see it: the loaded objects keep their old values for the rest of the request, '
                . 'and a later flush can write those values back.',
                htmlspecialchars($metadata->getName(), ENT_QUOTES),
                htmlspecialchars($table, ENT_QUOTES),
                $isDelete ? 'DELETE' : 'UPDATE',
                htmlspecialchars($table, ENT_QUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/bulk_write_on_loaded_entities',
                context: [
                    'entity'    => $metadata->getName(),
                    'is_delete' => $isDelete,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'Refresh or detach the entities after a bulk write',
                    tags: ['integrity', 'identity-map', 'bulk', 'dql'],
                ),
            ),
            queries: [$select, $write],
            backtrace: $write->backtrace,
        );

        return new IntegrityIssue($issueData->toArray());
    }
}
