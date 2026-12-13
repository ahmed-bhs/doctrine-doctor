<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$function = is_string($context['function'] ?? null) ? $context['function'] : 'RAND';
$table = is_string($context['table'] ?? null) ? $context['table'] : 'product';
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?php echo suggestionHeader('Pick random rows without sorting the whole table'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('<code>ORDER BY %s()</code> sorts every matching row of <code>%s</code> to keep a few.', $e($function), $e($table)) ?>
    <?= t('Pick a random position instead, and read from there with the index.') ?>
</div>

<div class="query-item"><pre><code class="language-php">$count = (int) $repository-&gt;createQueryBuilder('p')
    -&gt;select('COUNT(p.id)')
    -&gt;getQuery()-&gt;getSingleScalarResult();

$products = $repository-&gt;createQueryBuilder('p')
    -&gt;orderBy('p.id')
    -&gt;setFirstResult(random_int(0, max(0, $count - 5)))
    -&gt;setMaxResults(5)
    -&gt;getQuery()-&gt;getResult();</code></pre></div>

<p><?= t('The rows come out consecutive. When they must be independent, draw a few random ids between the smallest and largest id and load them with <code>findBy([\'id\' =&gt; $ids])</code>, drawing again for the gaps.') ?></p>
<p><?= t('For a small, rarely changing list (a few hundred rows), load it once, cache it, and shuffle it in PHP.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Choose random rows from a random position instead of sorting the whole table'),
];
