<?php

declare(strict_types=1);

/**
 * Template for a bulk UPDATE or DELETE on a table whose entities the request already loaded.
 * Context variables:
 * - entity: FQCN of the loaded entity
 * - is_delete: whether the bulk write is a DELETE
 */

/** @var array<string, mixed> $context */
$entity = is_string($context['entity'] ?? null) ? $context['entity'] : 'App\\Entity\\Product';
$isDelete = true === ($context['is_delete'] ?? false);
$e = fn (mixed $s): string => htmlspecialchars(is_string($s) ? $s : '', ENT_QUOTES, 'UTF-8');
$short = substr($entity, (int) strrpos('\\' . $entity, '\\'));
$alias = strtolower($short[0] ?? 'e');
$bulk = $isDelete
    ? sprintf('DELETE %s %s WHERE %s.archived = true', $short, $alias, $alias)
    : sprintf('UPDATE %s %s SET %s.stock = 0 WHERE %s.archived = true', $short, $alias, $alias, $alias);

ob_start();
?>
<?php echo suggestionHeader('Refresh or detach the entities after a bulk write'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('A DQL bulk query or a native SQL statement goes straight to the database: the unit of work does not see it.') ?>
    <?= t('The %s objects loaded earlier in the request keep their old values, and a later flush can write those values back.', '<code>' . $e($short) . '</code>') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before: the products loaded above still hold the old values
$products = $repository-&gt;findBy(['archived' =&gt; true]);
$em-&gt;createQuery('<?= $e($bulk) ?>')-&gt;execute();

// After: forget the stale objects once the bulk write is done
$em-&gt;createQuery('<?= $e($bulk) ?>')-&gt;execute();
$em-&gt;clear(); // or $em-&gt;refresh($product) for the few objects still in use</code></pre></div>

<p><?= t('If only a few entities change, loading them and changing them through the entities keeps the identity map, the lifecycle events and the version check in step.') ?></p>
<p><?= t('Run the bulk write before loading the entities when the order of the code allows it.') ?></p>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/dql-doctrine-query-language.html#update-queries', 'Doctrine ORM: DQL UPDATE queries'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Clear or refresh the entities a bulk UPDATE or DELETE changed behind the unit of work'),
];
