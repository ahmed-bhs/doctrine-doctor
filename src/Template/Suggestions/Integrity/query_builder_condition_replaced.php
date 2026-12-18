<?php

declare(strict_types=1);

/**
 * Template for a QueryBuilder where() or having() that replaces the conditions set before it.
 * Context variables:
 * - clause: where or having
 */

/** @var array<string, mixed> $context */
$clause = 'having' === ($context['clause'] ?? null) ? 'having' : 'where';
$adding = 'having' === $clause ? 'andHaving' : 'andWhere';

ob_start();
?>
<?php echo suggestionHeader('Add the condition instead of replacing it'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('%s() replaces every condition set before it on the builder. Only the first condition of a query goes in %s(), the next ones in %s().', $clause, $clause, $adding) ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before: e.enabled = 1 is dropped
$qb-&gt;select('count(e.id)')
    -&gt;from(Exam::class, 'e')
    -&gt;where('e.enabled = 1')
    -&gt;join('e.protocol', 'p')
    -&gt;where('p.id = :protocol');

// After
$qb-&gt;select('count(e.id)')
    -&gt;from(Exam::class, 'e')
    -&gt;where('e.enabled = 1')
    -&gt;join('e.protocol', 'p')
    -&gt;andWhere('p.id = :protocol');</code></pre></div>

<p><?= t('If replacing was the intent, remove the first condition: whoever reads the code believes it applies.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Use %s() for every condition after the first one', $adding),
];
