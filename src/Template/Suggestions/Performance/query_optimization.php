<?php

declare(strict_types=1);

/**
 * Variables provided by PhpTemplateRenderer::extract($context)
 * @var array<string, mixed> $context
 */
$code = (string) ($context['code'] ?? '');
$optimization = tr($context['optimization'] ?? '');
$executionTime = (float) ($context['execution_time'] ?? 0.0);
$threshold = (float) ($context['threshold'] ?? 0.0);
$e = fn (?string $str): string => htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');

// PHP code is shown as PHP, anything else as SQL
$isPHP = str_contains($code, '$') || str_contains($code, '->') || str_contains($code, '::');
$joins = $executionTime <= 0.0 && '' !== $optimization;
ob_start();
?>
<?php if ($joins) { ?>
<?php echo suggestionHeader('Join less in one query'); ?>
<div class="suggestion-content">
<div class="alert alert-warning"><?php echo $e($optimization); ?></div>
<?php } else { ?>
<?php echo suggestionHeader('Speed up this slow query'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?php echo t('The query took %sms, above the %sms threshold.', number_format($executionTime, 2), (string) $threshold); ?>
    <?php echo t('Run EXPLAIN on it to find the missing index or the scan.'); ?>
</div>
<?php } ?>
<div class="query-item"><pre><code class="language-<?php echo $isPHP ? 'php' : 'sql'; ?>"><?php echo $e($code); ?></code></pre></div>
<?php if (!$joins) { ?>
<p><?php echo t('Run it with EXPLAIN ANALYZE and look for:'); ?></p>
<ul>
    <li><?php echo t('<code>Rows Removed by Filter</code> much larger than the rows returned: the index does not cover the filter, add a composite index.'); ?></li>
    <li><?php echo t('An index on the ORDER BY column read for a LIMIT: index the filter column, then the sort column.'); ?></li>
    <li><?php echo t('A <code>Join Filter</code> with OR on two tables: move each branch into an <code>IN</code> subquery.'); ?></li>
    <li><?php echo t('A <code>Nested Loop</code> with far more actual rows than estimated: refresh the statistics with ANALYZE.'); ?></li>
    <li><?php echo t('<code>Sort Method: external merge</code> (PostgreSQL) or <code>Using temporary; Using filesort</code> (MySQL): the sort spills to disk, add an index or a LIMIT.'); ?></li>
</ul>
<?php if ('' !== $optimization) { ?>
<p><?php echo nl2br($e($optimization)); ?></p>
<?php } ?>
<?php } ?>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/stable/reference/improving-performance.html', 'Doctrine ORM Improving Performance'); ?>
</div>
<?php
$code = ob_get_clean();

return ['code' => $code, 'description' => $joins ? t('Join less in one query') : t('Optimize slow query (%.2fms)', $executionTime)];
