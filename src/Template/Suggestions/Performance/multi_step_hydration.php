<?php

declare(strict_types=1);

/**
 * Template for Multi-Step Hydration suggestion.
 * Context variables:
 * - join_count: Number of collection JOINs
 * - tables: Array of table names being joined
 * - sql: Original SQL query
 * - entity: FQCN of the entity the query starts from (optional)
 * - relations: association of that entity behind each joined table, null when unknown (optional)
 */
$joinCount = $context['join_count'] ?? 2;
$tables = $context['tables'] ?? [];
$sql = $context['sql'] ?? '';

$e = fn (?string $str): string => htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
$entity = $context['entity'] ?? null;
$entity = is_string($entity) && '' !== $entity ? $entity : 'App\\Entity\\YourEntity';
$relations = $context['relations'] ?? [];
$relations = is_array($relations) ? $relations : [];
$shortName = substr($entity, (int) strrpos('\\' . $entity, '\\'));
$alias = strtolower($shortName[0] ?? 'e');
$roots = '$' . lcfirst($shortName) . 's';
// A table name is not an association: without the mapped field, show a placeholder to replace.
$relationName = static fn (int $index, string $fallback): string => is_string($relations[$index] ?? null) && '' !== $relations[$index] ? $relations[$index] : $fallback;

ob_start();
?>
<?php echo suggestionHeader('Load each collection in its own query'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?php echo t('The query fetch-joins %d collections (%s), so their rows multiply:', (int) $joinCount, implode(', ', array_map(static fn (mixed $table): string => '<code>' . $e((string) $table) . '</code>', $tables))); ?>
    <?php echo t('1 user with 3 accounts and 2 sessions returns 6 rows. One query per collection returns 3 + 2 rows instead.'); ?>
    <?php echo t('An INNER JOIN multiplies the rows the same way as a LEFT JOIN once the collection is selected.'); ?>
</div>

<div class="query-item"><pre><code class="language-php">// Step 1: the roots with the first collection
<?php echo $e($roots); ?> = $em-&gt;createQuery('SELECT <?php echo $e($alias); ?>, c1 FROM <?php echo $e($entity); ?> <?php echo $e($alias); ?>

    LEFT JOIN <?php echo $e($alias); ?>.<?php echo $e($relationName(0, 'firstCollection')); ?> c1')-&gt;getResult();

// Step 2: same roots, next collection; the identity map fills the loaded objects
$em-&gt;createQuery('SELECT <?php echo $e($alias); ?>, c2 FROM <?php echo $e($entity); ?> <?php echo $e($alias); ?>

    LEFT JOIN <?php echo $e($alias); ?>.<?php echo $e($relationName(1, 'secondCollection')); ?> c2 WHERE <?php echo $e($alias); ?> IN (:roots)')
    -&gt;setParameter('roots', <?php echo $e($roots); ?>)
    -&gt;getResult();
<?php if ($joinCount > 2) { ?>
// Repeat step 2 for <?php echo $e($relationName(2, 'thirdCollection')); ?> and any further collection
<?php } ?></code></pre></div>

<?php echo suggestionDocLink('https://ocramius.github.io/blog/doctrine-orm-optimization-hydration', 'Read Marco Pivetta\'s article on multi-step hydration'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Load the %d fetch-joined collections in separate queries to avoid multiplying rows', $joinCount),
];
