<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$entity = is_string($context['entity'] ?? null) ? $context['entity'] : 'App\Entity\Invoice';
$table = is_string($context['table'] ?? null) ? $context['table'] : 'invoice';
$index = is_string($context['index'] ?? null) ? $context['index'] : 'idx_customer';
$columns = array_map(strval(...), is_array($context['columns'] ?? null) ? $context['columns'] : []);
$covering = is_string($context['covering'] ?? null) ? $context['covering'] : '';
$coveringColumns = array_map(strval(...), is_array($context['covering_columns'] ?? null) ? $context['covering_columns'] : []);
$coveringPrimary = true === ($context['covering_primary'] ?? false);
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
$shortEntity = substr((string) strrchr('\\' . $entity, '\\'), 1);
$quoted = static fn (array $names): string => implode(', ', array_map(static fn (string $name): string => "'" . $name . "'", $names));

ob_start();
?>
<?php echo suggestionHeader('Remove the index that another one already provides'); ?>
<div class="suggestion-content">
<div class="alert alert-info">
    <?php if ($coveringPrimary) { ?>
    <?= t('The primary key of <code>%s</code> starts with <code>%s</code>: every lookup on these columns already goes through it.', $e($table), $e(implode(', ', $columns))) ?>
    <?php } else { ?>
    <?= t('<code>%s</code> on <code>%s</code> starts with <code>%s</code>: every lookup on these columns can use it.', $e($covering), $e(implode(', ', $coveringColumns)), $e(implode(', ', $columns))) ?>
    <?php } ?>
    <?= t('<code>%s</code> answers no query the other one cannot, and the database still updates both on each write.', $e($index)) ?>
</div>

<div class="query-item"><pre><code class="language-php">// <?= $e($shortEntity) ?>

#[ORM\Index(name: '<?= $e($index) ?>', columns: [<?= $e($quoted($columns)) ?>])] // remove
<?php if (!$coveringPrimary && '' !== $covering) { ?>
#[ORM\Index(name: '<?= $e($covering) ?>', columns: [<?= $e($quoted($coveringColumns)) ?>])] // keep
<?php } ?></code></pre></div>

<p><?= t('Then generate the migration: it drops the index. On a large table, check first in the slow query log that no query names it in a hint such as <code>USE INDEX</code>.') ?></p>

<?php echo suggestionDocLink('https://dev.mysql.com/doc/refman/8.4/en/multiple-column-indexes.html', 'MySQL: Multiple-Column Indexes'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Remove a declared index whose columns another index of the table already starts with'),
];
