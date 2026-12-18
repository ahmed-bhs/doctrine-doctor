<?php

declare(strict_types=1);

/**
 * Template for an OFFSET pagination sorted on columns that do not identify a row.
 * Context variables:
 * - entity: FQCN of the paginated entity
 * - sort_field: first sorted field of the entity, null when the sort is on another table
 * - identifier_field: unique field that breaks ties (id)
 * - direction: ASC or DESC, the direction of the first sort
 */

/** @var array<string, mixed> $context */
$entity = $context['entity'] ?? 'App\\Entity\\Order';
$sort = is_string($context['sort_field'] ?? null) ? $context['sort_field'] : 'createdAt';
$id = is_string($context['identifier_field'] ?? null) ? $context['identifier_field'] : 'id';
$direction = 'DESC' === ($context['direction'] ?? null) ? 'DESC' : 'ASC';
$e = fn (mixed $s): string => htmlspecialchars(is_string($s) ? $s : '', ENT_QUOTES, 'UTF-8');
$short = substr((string) $entity, (int) strrpos('\\' . $entity, '\\'));
$alias = strtolower($short[0] ?? 'e');

ob_start();
?>
<?php echo suggestionHeader('End the sort with a unique column'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('Rows that share the same sort value have no order between them: the database can return them in a different order for each page.') ?>
    <?= t('A row then moves from one page to the next between two queries, and the user sees it twice or never.') ?>
    <?= t('Adding a unique column at the end of the sort gives every row its own place.') ?>
</div>

<div class="query-item"><pre><code class="language-php">$qb-&gt;orderBy('<?= $e($alias) ?>.<?= $e($sort) ?>', '<?= $e($direction) ?>')
   -&gt;addOrderBy('<?= $e($alias) ?>.<?= $e($id) ?>', '<?= $e($direction) ?>') // breaks the ties
   -&gt;setFirstResult($offset)
   -&gt;setMaxResults($limit);</code></pre></div>

<p><?= t('When the user chooses the sort column, add the unique column after their choice, whatever it is.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Add a unique column at the end of the ORDER BY of a paginated query'),
];
