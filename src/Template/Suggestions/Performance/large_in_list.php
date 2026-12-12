<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$column = is_string($context['column'] ?? null) ? $context['column'] : 'id';
$size = is_int($context['size'] ?? null) ? $context['size'] : 0;
$limit = is_int($context['limit'] ?? null) ? $context['limit'] : 65535;
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?php echo suggestionHeader('Let the database find the ids, or send them in chunks'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('The IN list on <code>%s</code> had %s values, bound one by one.', $e($column), $e((string) $size)) ?>
    <?= t('Past %s parameters, PostgreSQL and MySQL or MariaDB native prepares refuse the statement.', $e((string) $limit)) ?>
</div>

<p><?= t('When the ids come from an earlier query, select them in a subquery: the database never sends them to PHP and back.') ?></p>

<div class="query-item"><pre><code class="language-php">// Before
$ids = $orderRepository-&gt;findPaidIdsSince($date);
$lines = $lineRepository-&gt;createQueryBuilder('l')
    -&gt;where('l.order IN (:ids)')-&gt;setParameter('ids', $ids)
    -&gt;getQuery()-&gt;getResult();

// After
$paidOrders = $entityManager-&gt;createQueryBuilder()
    -&gt;select('o.id')-&gt;from(Order::class, 'o')
    -&gt;where('o.paidAt &gt;= :date')
    -&gt;getDQL();

$lines = $lineRepository-&gt;createQueryBuilder('l')
    -&gt;where(sprintf('l.order IN (%s)', $paidOrders))
    -&gt;setParameter('date', $date)
    -&gt;getQuery()-&gt;getResult();</code></pre></div>

<p><?= t('When the list really comes from outside (an import, a request), send it in chunks:') ?></p>

<div class="query-item"><pre><code class="language-php">foreach (array_chunk($ids, 1000) as $chunk) {
    $query-&gt;setParameter('ids', $chunk);
    foreach ($query-&gt;toIterable() as $line) {
        // ...
    }
    $entityManager-&gt;clear();
}</code></pre></div>

<?php echo suggestionDocLink('https://www.postgresql.org/docs/current/limits.html', 'PostgreSQL: Limits'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Replace a list of thousands of bound values with a subquery, or send it in chunks'),
];
