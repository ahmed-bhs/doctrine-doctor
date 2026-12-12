<?php

declare(strict_types=1);

/**
 * Template for an UPDATE or DELETE that has no WHERE clause.
 * Context variables:
 * - kind: UPDATE or DELETE
 * - table: the table written
 * - sql: the statement that ran
 */

/** @var array<string, mixed> $context */
$kind = 'UPDATE' === ($context['kind'] ?? null) ? 'UPDATE' : 'DELETE';
$table = is_string($context['table'] ?? null) ? $context['table'] : 'product';
$sql = is_string($context['sql'] ?? null) ? $context['sql'] : '';
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
$bulk = 'DELETE' === $kind ? "->delete(Product::class, 'p')" : "->update(Product::class, 'p')\n        ->set('p.archived', 'true')";

ob_start();
?>
<?php echo suggestionHeader('Refuse a bulk write that has no condition'); ?>
<div class="suggestion-content">
<div class="alert alert-danger">
    <?= t('This %s has no WHERE: it applied to every row of <code>%s</code>.', $e($kind), $e($table)) ?>
</div>

<div class="query-item"><pre><code class="language-sql"><?= $e($sql) ?></code></pre></div>

<p><?= t('When the condition is optional, an empty filter must stop the write, not widen it to the whole table:') ?></p>

<div class="query-item"><pre><code class="language-php">/** @param list&lt;int&gt; $ids */
public function archive(array $ids): int
{
    if ([] === $ids) {
        return 0; // nothing selected: nothing to write
    }

    return $this-&gt;createQueryBuilder('p')
        <?= $e($bulk) ?>

        -&gt;where('p.id IN (:ids)')
        -&gt;setParameter('ids', $ids)
        -&gt;getQuery()
        -&gt;execute();
}</code></pre></div>

<p><?= t('If emptying the table is intended, say so in a dedicated method or command, run outside the web request, and keep it out of the code that handles user input.') ?></p>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/batch-processing.html#dql-update', 'Doctrine ORM: DQL UPDATE and DELETE'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Stop an UPDATE or DELETE whose condition is missing instead of writing every row'),
];
