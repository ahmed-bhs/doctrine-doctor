<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$conditions = array_map(strval(...), is_array($context['conditions'] ?? null) ? $context['conditions'] : []);
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?php echo suggestionHeader('Move the condition from HAVING to WHERE'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('<code>%s</code> tests a grouped column, not an aggregate: WHERE gives the same result and filters before grouping.', $e(implode(' AND ', $conditions))) ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before
$qb-&gt;select('p.category, COUNT(p.id) AS total')
   -&gt;groupBy('p.category')
   -&gt;having('p.category = :category');

// After
$qb-&gt;select('p.category, COUNT(p.id) AS total')
   -&gt;where('p.category = :category')
   -&gt;groupBy('p.category');</code></pre></div>

<p><?= t('Keep in HAVING only what needs the groups: <code>COUNT()</code>, <code>SUM()</code> and the other aggregates, or their aliases.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Filter grouped columns in WHERE, before grouping, instead of in HAVING'),
];
