<?php

declare(strict_types=1);

/**
 * Template for a cursor pagination sorted on a column that does not identify a row.
 * Context variables:
 * - entity: FQCN of the paginated entity
 * - cursor_field: field the cursor compares (createdAt)
 * - identifier_field: unique field that breaks ties (id)
 * - cursor_paginator: whether Doctrine\ORM\Tools\Pagination\CursorPaginator exists (ORM 3.7+)
 */

/** @var array<string, mixed> $context */
$entity = $context['entity'] ?? 'App\\Entity\\AuditLog';
$cursor = $context['cursor_field'] ?? 'createdAt';
$id = $context['identifier_field'] ?? 'id';
$cursorPaginator = true === ($context['cursor_paginator'] ?? false);
$e = fn (mixed $s): string => htmlspecialchars(is_string($s) ? $s : '', ENT_QUOTES, 'UTF-8');
$short = substr((string) $entity, (int) strrpos('\\' . $entity, '\\'));
$alias = strtolower($short[0] ?? 'e');

ob_start();
?>
<?php echo suggestionHeader('Add a unique column to the sort and to the cursor'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('Two rows with the same %s can sit on both sides of a page boundary.', '<code>' . $e($cursor) . '</code>') ?>
    <?= t('With <code>&lt;</code> the next page skips the second one, with <code>&lt;=</code> it shows the first one again.') ?>
    <?= t('Sorting on %s then %s gives every row its own place, so the cursor resumes exactly after the last row shown.', '<code>' . $e($cursor) . '</code>', '<code>' . $e($id) . '</code>') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before: the cursor only knows the date
$qb-&gt;andWhere('<?= $e($alias) ?>.<?= $e($cursor) ?> &lt; :last<?= $e(ucfirst((string) $cursor)) ?>')
   -&gt;orderBy('<?= $e($alias) ?>.<?= $e($cursor) ?>', 'DESC');

// After: the date, then a unique column to break ties
$qb-&gt;andWhere('<?= $e($alias) ?>.<?= $e($cursor) ?> &lt; :last<?= $e(ucfirst((string) $cursor)) ?>
       OR (<?= $e($alias) ?>.<?= $e($cursor) ?> = :last<?= $e(ucfirst((string) $cursor)) ?> AND <?= $e($alias) ?>.<?= $e($id) ?> &lt; :last<?= $e(ucfirst((string) $id)) ?>)') //!
   -&gt;orderBy('<?= $e($alias) ?>.<?= $e($cursor) ?>', 'DESC')
   -&gt;addOrderBy('<?= $e($alias) ?>.<?= $e($id) ?>', 'DESC')
   -&gt;setParameter('last<?= $e(ucfirst((string) $cursor)) ?>', $last-&gt;get<?= $e(ucfirst((string) $cursor)) ?>())
   -&gt;setParameter('last<?= $e(ucfirst((string) $id)) ?>', $last-&gt;get<?= $e(ucfirst((string) $id)) ?>());</code></pre></div>

<?php if ($cursorPaginator) { ?>
<p><?= t('<code>CursorPaginator</code> (ORM 3.7+) writes this condition from the ORDER BY, but it does not add the tiebreaker: keep a unique column last in the ORDER BY.') ?></p>
<div class="query-item"><pre><code class="language-php">$qb-&gt;orderBy('<?= $e($alias) ?>.<?= $e($cursor) ?>', 'DESC')-&gt;addOrderBy('<?= $e($alias) ?>.<?= $e($id) ?>', 'DESC');
$page = (new CursorPaginator(50))-&gt;paginate($qb, $request-&gt;query-&gt;get('cursor'));</code></pre></div>
<?php } ?>

<p><?= t('An index on (<code>%s</code>, <code>%s</code>) serves both the filter and the sort.', $e($cursor), $e($id)) ?></p>

<?php echo suggestionDocLink('https://use-the-index-luke.com/sql/partial-results/fetch-next-page', 'Use The Index, Luke! Fetching the next page'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Add a unique column to the ORDER BY and the cursor of a keyset pagination'),
];
