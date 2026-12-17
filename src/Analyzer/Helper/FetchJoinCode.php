<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Helper;

use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Template\SourceFiles;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use Doctrine\ORM\Mapping\ManyToManyInverseSideMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\Mapping\OneToManyAssociationMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;

/**
 * Writes the query builder code of a suggestion with the entities and associations of the application.
 *
 * @phpstan-type Join array{alias: string, from: string, field: string, collection: bool, type: string}
 */
final readonly class FetchJoinCode
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SqlStructureExtractor $sqlExtractor,
        private CollectionJoinDetector $collectionJoinDetector,
    ) {
    }

    /**
     * The query with its joins, then without the collections it only loads, each one in its own query.
     * Null when the SQL cannot be matched with the mapping.
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    public function withoutCollections(string $sql): ?string
    {
        $root = $this->sqlExtractor->extractMainTable($sql);
        $metadata = null === $root ? null : $this->collectionJoinDetector->buildMetadataMap()[$root['table']] ?? null;
        $joins = $this->collectionJoinDetector->associations($sql);
        if (null === $root || !$metadata instanceof ClassMetadata || null === $joins || [] === $joins) {
            return null;
        }

        if ($metadata->isInheritanceTypeSingleTable()) {
            $metadata = $this->entityManager->getClassMetadata($metadata->rootEntityName);
        }

        $rootAlias = $root['alias'] ?? $root['table'];
        $names = $this->aliases($rootAlias, $metadata, $joins);
        $selected = (string) $this->sqlExtractor->extractSelectClause($sql);
        $filters = 1 === preg_match('/\b(?:WHERE|GROUP BY|ORDER BY|HAVING)\b.*/is', $sql, $match) ? $match[0] : '';

        // A collection goes with the joins that start from it, unless one of them filters or sorts the query.
        $moved = [];
        foreach ($joins as $join) {
            if ($join['from'] !== $rootAlias || !$join['collection']) {
                continue;
            }
            $branch = [$join];
            foreach ($joins as $other) {
                if (\in_array($other['from'], array_column($branch, 'alias'), true)) {
                    $branch[] = $other;
                }
            }
            if (array_all($branch, fn (array $part): bool => !$this->reads($filters, $part['alias'])) && $this->reads($selected, $join['alias'])) {
                $moved[] = $branch;
            }
        }

        $movedAliases = array_column(array_merge(...$moved), 'alias');
        $kept = array_values(array_filter($joins, static fn (array $join): bool => !\in_array($join['alias'], $movedAliases, true)));
        $line = fn (array $join): string => $this->joinLine($join, $names, $this->reads($selected, $join['alias']));
        $entity = $this->shortName($metadata);
        $builder = \sprintf("\$em->getRepository(%s::class)->createQueryBuilder('%s')", $entity, $names[$rootAlias]);

        if ([] === $moved) {
            return "// Remove the joins whose data the page does not show\n" . $builder . "\n" . implode("\n", array_map($line, $joins));
        }

        $variable = '$' . lcfirst($entity) . 's';
        $code = "// Before\n{$variable} = {$builder}\n" . implode("\n", array_map($line, $joins))
            . "\n    ->getQuery()->getResult();\n\n// After: same filters, without the collections\n{$variable} = {$builder}\n"
            . implode('', array_map(static fn (array $join): string => $line($join) . "\n", $kept))
            . '    ->getQuery()->getResult();';
        foreach ($moved as $branch) {
            $code .= "\n\n// Then each collection in its own query\n{$builder}\n" . implode("\n", array_map($line, $branch))
                . \sprintf("\n    ->where('%s IN (:ids)')->setParameter('ids', %s)\n    ->getQuery()->getResult();", $names[$rootAlias], $variable);
        }

        return $code;
    }

    /**
     * The associations behind queries that each load one entity by its id, as read in the code that triggers them.
     *
     * @param array<string, list<QueryData>> $queries by table of the loaded entity
     * @return array{relation: string, code: string}|null null when no association can be named with certainty
     */
    public function forLazyLoads(array $queries): ?array
    {
        $map = $this->collectionJoinDetector->buildMetadataMap();
        $fields = [];
        foreach ($queries as $table => $group) {
            $known = [];
            foreach ($group as $query) {
                $caller = isset($map[$table]) ? $this->caller($query->backtrace ?? [], $map[$table]) : null;
                if (null === $caller) {
                    continue;
                }
                $key = $caller['file'] . ':' . $caller['line'];
                $known[$key] ??= $this->associationRead($caller, $map[$table]) ?? [];
                if ([] !== $known[$key]) {
                    [$class, $field] = $known[$key];
                    $fields[$class][$field] = $this->entityManager->getClassMetadata($class)->getAssociationTargetClass($field);
                }
            }
        }

        if ([] === $fields) {
            return null;
        }

        $labels = [];
        foreach ($fields as $class => $targets) {
            foreach (array_keys($targets) as $field) {
                $labels[] = $this->shortName($this->entityManager->getClassMetadata($class)) . '.' . $field;
            }
        }

        return ['relation' => implode(', ', $labels), 'code' => $this->queries($fields)];
    }

    /**
     * @param array{entity: class-string, field: string} $owner
     * @return array{relation: string, code: string}
     */
    public function forAssociation(array $owner): array
    {
        $metadata = $this->entityManager->getClassMetadata($owner['entity']);

        return [
            'relation' => $this->shortName($metadata) . '.' . $owner['field'],
            'code' => $this->queries([$metadata->getName() => [$owner['field'] => $metadata->getAssociationTargetClass($owner['field'])]]),
        ];
    }

    /**
     * The collection that a query loads for one owner, with the code that loads it for all of them.
     *
     * @return array{entity: string, field: string, target: string, code: string}|null null when the mapping has no single match
     */
    public function forCollection(string $sql): ?array
    {
        $root = $this->sqlExtractor->extractMainTable($sql);
        if (null === $root || 1 !== preg_match('/\bWHERE\s+(\w+)\.(\w+)\s*=\s*\?/i', $sql, $where)) {
            return null;
        }

        $table = $where[1] === $root['alias'] ? $root['table'] : $where[1];
        $found = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->getAssociationMappings() as $field => $mapping) {
                if (\in_array([$table, $where[2]], $this->ownerColumns($mapping), true)) {
                    $owner = $this->entityManager->getClassMetadata($mapping->inherited ?? $metadata->getName());
                    $found[$owner->getName() . '.' . $field] = ['entity' => $this->shortName($owner), 'field' => (string) $field, 'target' => $this->shortName($this->entityManager->getClassMetadata($mapping->targetEntity))];
                }
            }
        }

        if (1 !== \count($found)) {
            return null;
        }

        $found = array_values($found)[0];
        $entity = $found['entity'];
        $used = [];
        $from = $this->freeAlias($entity, $used);
        $alias = $this->freeAlias($found['field'], $used);
        $variable = '$' . lcfirst($entity) . 's';

        // Its own query: joined to the first one, it would multiply the rows of the collections already there.
        return $found + ['code' => "// Once {$variable} is loaded, before the loop\n\$em->getRepository({$entity}::class)->createQueryBuilder('{$from}')"
            . "\n    ->leftJoin('{$from}.{$found['field']}', '{$alias}')->addSelect('{$alias}')"
            . "\n    ->where('{$from} IN (:ids)')->setParameter('ids', {$variable})\n    ->getQuery()->getResult();"];
    }

    /**
     * The table and columns that hold the owner of a collection.
     *
     * @return list<array{string, string}>
     */
    private function ownerColumns(AssociationMapping $mapping): array
    {
        if ($mapping instanceof ManyToManyOwningSideMapping) {
            return array_map(static fn (JoinColumnMapping $column): array => [$mapping->joinTable->name, $column->name], array_values($mapping->joinTable->joinColumns));
        }
        if (!$mapping instanceof ManyToManyInverseSideMapping && !$mapping instanceof OneToManyAssociationMapping) {
            return [];
        }

        $target = $this->entityManager->getClassMetadata($mapping->targetEntity);
        $owning = $target->hasAssociation($mapping->mappedBy) ? $target->getAssociationMapping($mapping->mappedBy) : null;

        return match (true) {
            $owning instanceof ManyToManyOwningSideMapping => array_map(static fn (JoinColumnMapping $column): array => [$owning->joinTable->name, $column->name], array_values($owning->joinTable->inverseJoinColumns)),
            $owning instanceof ToOneOwningSideMapping => array_map(static fn (JoinColumnMapping $column): array => [$target->getTableName(), $column->name], array_values($owning->joinColumns)),
            default => [],
        };
    }

    /**
     * @param non-empty-array<class-string, array<string, class-string>> $fields
     */
    private function queries(array $fields): string
    {
        // Post.author then Author.company make one chain, started by the entity nothing else loads.
        $blocks = [];
        $written = [];
        $targeted = array_merge(...array_map(array_values(...), array_values($fields)));
        $starts = array_values(array_filter(array_keys($fields), static fn (string $class): bool => !\in_array($class, $targeted, true)));
        foreach ([...$starts, ...array_keys($fields)] as $class) {
            if (isset($written[$class])) {
                continue;
            }
            $entity = $this->shortName($this->entityManager->getClassMetadata($class));
            $used = [];
            $alias = $this->freeAlias($entity, $used);
            $blocks[] = "// In the query that loads {$entity}\n\$em->getRepository({$entity}::class)->createQueryBuilder('{$alias}')"
                . $this->fetchJoins($class, $alias, $fields, $used, $written) . "\n    ->getQuery()->getResult();";
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @param array<class-string, array<string, class-string>> $fields
     * @param array<string, true> $used
     * @param array<string, true> $written
     */
    private function fetchJoins(string $class, string $from, array $fields, array &$used, array &$written): string
    {
        if (isset($written[$class])) {
            return '';
        }
        $written[$class] = true;

        $code = '';
        foreach ($fields[$class] ?? [] as $field => $target) {
            $alias = $this->freeAlias($field, $used);
            $code .= "\n    ->leftJoin('{$from}.{$field}', '{$alias}')->addSelect('{$alias}')" . $this->fetchJoins($target, $alias, $fields, $used, $written);
        }

        return $code;
    }

    /**
     * The application line that uses the loaded entity: the first one outside its own class.
     *
     * @param array<mixed> $backtrace
     * @param ClassMetadata<object> $target
     * @return array{file: string, line: int, class: string, call: string, method: string}|null
     */
    private function caller(array $backtrace, ClassMetadata $target): ?array
    {
        $backtrace = array_values($backtrace);
        $method = '';
        foreach ($backtrace as $index => $frame) {
            $next = $backtrace[$index + 1] ?? null;
            // Twig reads the entity from its own code: the method is the last one called on the entity.
            if (\is_array($frame) && \is_string($frame['class'] ?? null) && \is_string($frame['function'] ?? null) && is_a($frame['class'], $target->getName(), true)) {
                $method = $frame['function'];
            }
            if (!\is_array($frame) || !\is_string($frame['file'] ?? null) || str_contains(str_replace('\\', '/', $frame['file']), '/vendor/')) {
                continue;
            }

            $class = \is_array($next) && \is_string($next['class'] ?? null) ? $next['class'] : '';
            if ('' !== $class && is_a($target->getName(), $class, true)) {
                continue;
            }

            return ['file' => $frame['file'], 'line' => (int) ($frame['line'] ?? 0), 'class' => $class, 'call' => \is_string($frame['function'] ?? null) ? $frame['function'] : '', 'method' => $method];
        }

        return null;
    }

    /**
     * The association read just before the call: "author" of Post in $comment->getPost()->getAuthor()->getName(),
     * or in {{ comment.post.author.name }}.
     *
     * @param array{file: string, line: int, class: string, call: string, method: string} $caller
     * @param ClassMetadata<object> $target
     * @return array{0: class-string, 1: string}|null
     */
    private function associationRead(array $caller, ClassMetadata $target): ?array
    {
        $template = SourceFiles::templateLine($caller['file'], $caller['line']);
        $found = [];
        foreach (null === $template ? $this->phpPaths($caller) : $this->twigPaths($template[0], $template[1], $caller['method']) as $path) {
            $association = $this->associationOf($path['names'], $path['variable'], $path['class'], $target);
            if (null === $association) {
                return null;
            }
            $found[implode('.', $association)] = $association;
        }

        return 1 === \count($found) ? array_values($found)[0] : null;
    }

    /**
     * @param array{file: string, line: int, class: string, call: string, method: string} $caller
     * @return list<array{names: list<string>, variable: string, class: ?string}>
     */
    private function phpPaths(array $caller): array
    {
        $line = is_file($caller['file']) ? (file($caller['file']) ?: [])[$caller['line'] - 1] ?? '' : '';
        if ('' === $caller['call'] || 1 !== preg_match('/(\$\w+)((?:\??->\w+(?:\(\))?)+)\??->' . preg_quote($caller['call'], '/') . '\(/', $line, $match)) {
            return [];
        }

        preg_match_all('/->(?:get(?=[A-Z]))?(\w+)/', $match[2], $steps);

        return [['names' => array_map(lcfirst(...), $steps[1]), 'variable' => ltrim($match[1], '$'), 'class' => '$this' === $match[1] ? $caller['class'] : null]];
    }

    /**
     * The paths of a template line that end with the method called on the entity.
     *
     * @return list<array{names: list<string>, variable: string, class: null}>
     */
    private function twigPaths(string $file, int $line, string $method): array
    {
        $lines = is_file($file) ? \array_slice(file($file) ?: [], 0, $line) : [];
        $read = lcfirst((string) preg_replace('/^(?:get|is|has)(?=[A-Z])/', '', $method));
        preg_match_all('/(?<![\w.\'"])([a-z_]\w*)((?:\??\.\w+(?:\(\))?)+)/i', $lines[$line - 1] ?? '', $matches, PREG_SET_ORDER);

        $paths = [];
        foreach ($matches as $match) {
            $names = $this->twigNames($match[2]);
            // {{ post.author }} prints the entity itself.
            $end = '__toString' === $method ? \count($names) : array_search($read, $names, true);
            if (\is_int($end) && $end > 0) {
                $names = \array_slice($names, 0, $end);
                // {% for comment in post.comments %}: comment comes from "comments".
                if (1 === $end && preg_match_all('/\{%-?\s*for\s+(?:\w+\s*,\s*)?' . $match[1] . '\s+in\s+\w+((?:\??\.\w+(?:\(\))?)+)/', implode('', $lines), $loops) > 0) {
                    $source = $this->twigNames((string) end($loops[1]));
                    $names = [(string) end($source), ...$names];
                }
                $paths[] = ['names' => $names, 'variable' => $match[1], 'class' => null];
            }
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    private function twigNames(string $path): array
    {
        preg_match_all('/\.(?:get(?=[A-Z]))?(\w+)/', $path, $steps);

        return array_map(lcfirst(...), $steps[1]);
    }

    /**
     * @param list<string> $names the associations read one after the other, the last one gives the target
     * @param string $variable the variable they start from
     * @param ?string $class the class they start from, when it is known
     * @param ClassMetadata<object> $target
     * @return array{0: class-string, 1: string}|null
     */
    private function associationOf(array $names, string $variable, ?string $class, ClassMetadata $target): ?array
    {
        $field = array_pop($names);
        $before = array_pop($names);

        $all = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $owners = [];
        foreach ($all as $metadata) {
            if (null !== $field && $metadata->hasAssociation($field) && $metadata->isSingleValuedAssociation($field)
                && is_a($target->getName(), $metadata->getAssociationTargetClass($field), true)) {
                $owner = $metadata->getAssociationMapping($field)->inherited ?? $metadata->getName();
                $owners[$owner] = $owner;
            }
        }

        // What comes before tells which entity it is: the target of "post", or the class of $this.
        $possible = null === $before && null !== $class ? [$class] : [];
        foreach ($all as $metadata) {
            if (null !== $before && $metadata->hasAssociation($before)) {
                $possible[] = $metadata->getAssociationTargetClass($before);
            }
        }
        if ([] !== $possible) {
            $owners = array_filter($owners, static fn (string $owner): bool => array_any($possible, static fn (string $class): bool => is_a($class, $owner, true)));
        }

        // $comment is a Comment when several entities are left.
        if (\count($owners) > 1 && null === $before) {
            $owners = array_filter($owners, fn (string $owner): bool => 0 === strcasecmp($this->shortName($this->entityManager->getClassMetadata($owner)), $variable));
        }

        return null !== $field && 1 === \count($owners) ? [array_values($owners)[0], $field] : null;
    }

    /**
     * @param ClassMetadata<object> $root
     * @param list<Join> $joins
     * @return array<string, string> short DQL alias by SQL alias
     */
    private function aliases(string $rootAlias, ClassMetadata $root, array $joins): array
    {
        $used = [];
        $names = [$rootAlias => $this->freeAlias($this->shortName($root), $used)];
        foreach ($joins as $join) {
            $names[$join['alias']] = $this->freeAlias($join['field'], $used);
        }

        return $names;
    }

    /**
     * @param array<string, true> $used
     */
    private function freeAlias(string $name, array &$used): string
    {
        $letter = strtolower($name[0] ?? 'e');
        for ($alias = $letter, $number = 2; isset($used[$alias]); ++$number) {
            $alias = $letter . $number;
        }
        $used[$alias] = true;

        return $alias;
    }

    /**
     * @param Join $join
     * @param array<string, string> $names
     */
    private function joinLine(array $join, array $names, bool $fetched): string
    {
        $alias = $names[$join['alias']];

        return \sprintf("    ->%s('%s.%s', '%s')", 'LEFT' === $join['type'] ? 'leftJoin' : 'innerJoin', $names[$join['from']], $join['field'], $alias)
            . ($fetched ? "->addSelect('{$alias}')" : '');
    }

    private function reads(string $sql, string $alias): bool
    {
        return 1 === preg_match('/(?<![\w.])[`"]?' . preg_quote($alias, '/') . '[`"]?\./', $sql);
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function shortName(ClassMetadata $metadata): string
    {
        return substr((string) strrchr('\\' . $metadata->getName(), '\\'), 1);
    }
}
