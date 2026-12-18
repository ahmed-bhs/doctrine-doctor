<?php

declare(strict_types=1);

/**
 * Template for a numeric field read, changed in PHP and written back.
 * Context variables:
 * - entity: short name of the entity (Account)
 * - field: the counter field (loginFailure)
 * - operator: + or -
 * - amount: the change (1, or :delta when it is not a literal)
 * - in_loop: the change runs for each row of a loop
 */

/** @var array<string, mixed> $context */
$entity = is_string($context['entity'] ?? null) ? $context['entity'] : 'Account';
$field = is_string($context['field'] ?? null) ? $context['field'] : 'loginFailure';
$operator = '-' === ($context['operator'] ?? null) ? '-' : '+';
$amount = is_string($context['amount'] ?? null) ? $context['amount'] : '1';
$inLoop = true === ($context['in_loop'] ?? false);
$e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$alias = strtolower($entity[0] ?? 'e');

ob_start();
?>
<?php echo suggestionHeader('Let the database change the counter'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('Between the read and the flush, another request can change the same row. The flush then writes a value computed from the old one: the other change is lost.') ?>
</div>

<p><?= t('An UPDATE that computes the new value from the column is atomic: the database applies the changes one after the other.') ?></p>
<div class="query-item"><pre><code class="language-php">$this-&gt;em-&gt;createQuery(
<?php if ($inLoop) { ?>
    'UPDATE <?= $e($entity) ?> <?= $e($alias) ?> SET <?= $e($alias) ?>.<?= $e($field) ?> = <?= $e($alias) ?>.<?= $e($field) ?> <?= $e($operator) ?> <?= $e($amount) ?> WHERE ...' // <?= t('the rows the loop changes') ?>

)-&gt;setParameters([...])-&gt;execute();</code></pre></div>
<?php } else { ?>
    'UPDATE <?= $e($entity) ?> <?= $e($alias) ?> SET <?= $e($alias) ?>.<?= $e($field) ?> = <?= $e($alias) ?>.<?= $e($field) ?> <?= $e($operator) ?> <?= $e($amount) ?> WHERE <?= $e($alias) ?>.id = :id'
)-&gt;setParameters(['id' =&gt; $<?= $e(lcfirst($entity)) ?>-&gt;getId()<?= ':delta' === $amount ? ", 'delta' =&gt; \$delta" : '' ?>])-&gt;execute();</code></pre></div>
<?php } ?>

<p><?= t('The entity already loaded keeps the old value: refresh it if the request reads it again. When the new value depends on more than the column, read the row with a pessimistic lock inside a transaction instead.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Change the counter with one UPDATE instead of reading and writing it back'),
];
