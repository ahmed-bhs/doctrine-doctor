<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$table = (string) ($context['table'] ?? 'table');
$indexName = (string) ($context['index_name'] ?? 'idx');
$columns = array_values(array_map(strval(...), (array) ($context['columns'] ?? [])));
$rows = (int) ($context['rows'] ?? 0);
$filtered = (string) ($context['filtered'] ?? '');
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');

$columnsList = [] === $columns ? 'used_column, filtered_column' : implode(', ', $columns);
$newIndexName = 'IDX_' . strtoupper($table) . '_' . strtoupper(implode('_', [] === $columns ? ['COLUMNS'] : $columns));

ob_start();
?>
<?php echo suggestionHeader('Cover the filtered columns in one index'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('<code>%s</code> reads about %d rows of <code>%s</code>, and the WHERE keeps %s%% of them.', $e($indexName), $rows, $e($table), $e($filtered)) ?>
    <?= t('An index on all the filtered columns reads only the matching rows.') ?>
</div>

<div class="query-item"><pre><code class="language-php">public function up(Schema $schema): void
{
    $this-&gt;addSql('CREATE INDEX <?php echo $e($newIndexName); ?> ON <?php echo $e($table); ?> (<?php echo $e($columnsList); ?>)');
}</code></pre></div>

<p><?= t('Put the columns compared with <code>=</code> first, then the ones used in a range. On PostgreSQL, a partial index fits a filter on a fixed value, such as <code>WHERE status = \'shipped\'</code>.') ?></p>
<p><?= t('The rows come from EXPLAIN estimates: check the gain with EXPLAIN ANALYZE before and after.') ?></p>

<?php echo suggestionDocLink('https://pganalyze.com/docs/query-advisor/insights/inefficient-index-use', 'pganalyze: Inefficient Index Use'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Cover the filtered columns of %s in one index so it reads only the matching rows', $table),
];
