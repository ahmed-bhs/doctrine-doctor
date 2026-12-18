<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\MetadataAnalyzerTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Concern\ShortClassNameTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Detects an index declared in the mapping that another index of the same
 * table already provides: one whose columns start with the same columns, in the
 * same order, or the primary key or a unique index on those columns. The
 * database can serve every lookup of the redundant index with the other one,
 * but still writes both on each INSERT, UPDATE and DELETE.
 *
 * Read from the schema SchemaTool builds from the mapping, so indexes DBAL
 * already merges are not reported. Only declared indexes are: the ones
 * Doctrine adds for foreign keys are left alone, the mapping cannot drop them.
 */
class RedundantIndexAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;
    use ShortClassNameTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(function () {
            try {
                $allMetadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
                $schema      = new SchemaTool($this->entityManager)->getSchemaFromMetadata($allMetadata);
            } catch (\Throwable $exception) {
                CaughtExceptions::record($exception);
                return;
            }

            foreach ($allMetadata as $metadata) {
                // Every class of an inheritance tree shares the root's table, or adds its own (class table inheritance).
                if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || !$schema->hasTable($metadata->getTableName())) {
                    continue;
                }

                if ($metadata->isInheritanceTypeSingleTable() && $metadata->name !== $metadata->rootEntityName) {
                    continue;
                }

                yield from $this->analyzeTable($metadata, $schema->getTable($metadata->getTableName()));
            }
        });
    }

    public function getName(): string
    {
        return 'Redundant Index Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects declared indexes that another index of the same table already provides';
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @return iterable<PerformanceIssue>
     */
    private function analyzeTable(ClassMetadata $metadata, Table $table): iterable
    {
        $indexes = $table->getIndexes();

        foreach ($this->declaredIndexes($metadata, $indexes) as $redundant) {
            if (!$this->isPlain($redundant) || $redundant->isUnique()) {
                continue;
            }

            foreach ($indexes as $covering) {
                if ($covering !== $redundant && $this->covers($covering, $redundant)) {
                    yield $this->createIssue($metadata, $metadata->getTableName(), $redundant, $covering);

                    break;
                }
            }
        }
    }

    /**
     * The indexes of the table that the mapping declares with #[Index].
     *
     * @param array<string, Index> $indexes
     * @return list<Index>
     */
    private function declaredIndexes(ClassMetadata $metadata, array $indexes): array
    {
        $declared = [];

        foreach ($metadata->table['indexes'] ?? [] as $name => $definition) {
            $columns = $this->resolveColumns($metadata, $definition);

            foreach ($indexes as $index) {
                $sameName = is_string($name) && 0 === strcasecmp($this->indexName($index), $name);
                $unnamed  = !is_string($name) && !$index->isUnique() && $this->columns($index) === $columns;

                if ($sameName || $unnamed) {
                    $declared[] = $index;

                    break;
                }
            }
        }

        return $declared;
    }

    /**
     * @param array<string, mixed> $definition
     * @return list<string>
     */
    private function resolveColumns(ClassMetadata $metadata, array $definition): array
    {
        if (is_array($definition['columns'] ?? null)) {
            return $this->lower(array_values(array_filter($definition['columns'], is_string(...))));
        }

        $columns = [];
        foreach (is_array($definition['fields'] ?? null) ? $definition['fields'] : [] as $field) {
            if (is_string($field) && $metadata->hasField($field)) {
                $columns[] = $metadata->getColumnName($field);
            }
        }

        return $this->lower($columns);
    }

    /**
     * Another index covers this one when its columns start with all of this
     * one's, in the same order. With the same columns, only a primary or unique
     * index covers it: of two plain twins, the one whose name sorts first is kept.
     */
    private function covers(Index $covering, Index $redundant): bool
    {
        if (!$this->isPlain($covering)) {
            return false;
        }

        $coveringColumns  = $this->columns($covering);
        $redundantColumns = $this->columns($redundant);

        if (array_slice($coveringColumns, 0, count($redundantColumns)) !== $redundantColumns) {
            return false;
        }

        if (count($coveringColumns) > count($redundantColumns)) {
            return true;
        }

        return $covering->isPrimary() || $covering->isUnique() || $this->sortsFirst($covering, $redundant);
    }

    private function sortsFirst(Index $first, Index $second): bool
    {
        return strcmp(strtolower($this->indexName($first)), strtolower($this->indexName($second))) < 0;
    }

    /**
     * A partial, prefix-length, full-text or spatial index answers other queries: it is never compared.
     */
    private function isPlain(Index $index): bool
    {
        return [] === $index->getFlags()
            && !$index->hasOption('where')
            && !$index->hasOption('lengths');
    }

    /**
     * DBAL 4 deprecates Index::getName() in favour of getObjectName().
     */
    private function indexName(Index $index): string
    {
        if (method_exists($index, 'getObjectName')) {
            /** @phpstan-ignore method.internalClass */
            return $index->getObjectName()->getIdentifier()->getValue();
        }

        return $index->getName(); // @phpstan-ignore method.internalClass
    }

    /**
     * DBAL 4 deprecates Index::getColumns() in favour of getIndexedColumns().
     *
     * @return list<string>
     */
    private function columns(Index $index): array
    {
        if (method_exists($index, 'getIndexedColumns')) {
            return $this->lower(array_map(
                static fn ($column): string => $column->getColumnName()->getIdentifier()->getValue(),
                array_values($index->getIndexedColumns()),
            ));
        }

        return $this->lower(array_values($index->getColumns()));
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function lower(array $columns): array
    {
        return array_map(static fn (string $column): string => strtolower(trim($column, '`"[]')), $columns);
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function createIssue(ClassMetadata $metadata, string $table, Index $redundant, Index $covering): PerformanceIssue
    {
        $short           = $this->shortClassName($metadata->getName());
        $redundantLabel  = sprintf('<code>%s</code> (<code>%s</code>)', htmlspecialchars($this->indexName($redundant), ENT_NOQUOTES), htmlspecialchars(implode(', ', $this->columns($redundant)), ENT_NOQUOTES));
        $coveringLabel   = $covering->isPrimary()
            ? sprintf(Translator::format('the primary key (<code>%s</code>)'), htmlspecialchars(implode(', ', $this->columns($covering)), ENT_NOQUOTES))
            : sprintf('<code>%s</code> (<code>%s</code>)', htmlspecialchars($this->indexName($covering), ENT_NOQUOTES), htmlspecialchars(implode(', ', $this->columns($covering)), ENT_NOQUOTES));

        return new PerformanceIssue(new IssueData(
            type: IssueType::REDUNDANT_INDEX->value,
            title: sprintf('Redundant Index: %s.%s', $table, $this->indexName($redundant)),
            description: sprintf(
                Translator::format('<code>%s</code> declares the index %s on <code>%s</code>, but %s already starts with the same columns. Every lookup can use it, while both are written on each INSERT, UPDATE and DELETE.'),
                htmlspecialchars($short, ENT_NOQUOTES),
                $redundantLabel,
                htmlspecialchars($table, ENT_NOQUOTES),
                $coveringLabel,
            ),
            severity: Severity::info(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/redundant_index',
                context: [
                    'entity'           => $metadata->getName(),
                    'table'            => $table,
                    'index'            => $this->indexName($redundant),
                    'columns'          => $this->columns($redundant),
                    'covering'         => $this->indexName($covering),
                    'covering_columns' => $this->columns($covering),
                    'covering_primary' => $covering->isPrimary(),
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::info(),
                    title: 'Remove the index that another one already provides',
                    tags: ['performance', 'index', 'mapping'],
                ),
            ),
        )->toArray() + ['entity' => $metadata->getName()]);
    }
}
