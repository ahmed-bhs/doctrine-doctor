<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$table = is_string($context['table'] ?? null) ? $context['table'] : 'join_table';
$rows = is_int($context['rows'] ?? null) ? $context['rows'] : 0;
$field = is_string($context['field'] ?? null) ? $context['field'] : 'tags';
$target = is_string($context['target'] ?? null) ? $context['target'] : null;
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
$shortName = static fn (?string $class, string $default): string => null === $class ? $default : substr((string) strrchr('\\' . $class, '\\'), 1);

$targetName = $shortName($target, 'Tag');
$method = ucfirst($field);

ob_start();
?>
<?php echo suggestionHeader('Change the collection in place instead of replacing it'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('Doctrine deleted every row of <code>%s</code> for the owner, then inserted %s rows back one INSERT at a time.', $e($table), $e((string) $rows)) ?>
    <?= t('A collection replaced by a new one, or cleared then filled again, has lost its snapshot: Doctrine no longer knows which rows were already there.') ?>
</div>

<p><?= t('Keep the collection Doctrine loaded, and add or remove only the elements that differ. The flush then writes one DELETE per removed element and one INSERT per added element.') ?></p>

<div class="query-item"><pre><code class="language-php">// Before: every row is deleted, then inserted again at flush
public function set<?= $e($method) ?>(array $<?= $e($field) ?>): void
{
    $this-&gt;<?= $e($field) ?> = new ArrayCollection($<?= $e($field) ?>);
}

// After: only the rows that changed are written
/** @param list&lt;<?= $e($targetName) ?>&gt; $<?= $e($field) ?> */
public function set<?= $e($method) ?>(array $<?= $e($field) ?>): void
{
    foreach ($this-&gt;<?= $e($field) ?>-&gt;toArray() as $current) {
        if (!in_array($current, $<?= $e($field) ?>, true)) {
            $this-&gt;<?= $e($field) ?>-&gt;removeElement($current);
        }
    }

    foreach ($<?= $e($field) ?> as $item) {
        if (!$this-&gt;<?= $e($field) ?>-&gt;contains($item)) {
            $this-&gt;<?= $e($field) ?>-&gt;add($item);
        }
    }
}</code></pre></div>

<p><?= t('The same applies to <code>$collection-&gt;clear()</code> followed by <code>add()</code>: clearing a loaded collection also makes Doctrine delete all its rows.') ?></p>
<p><?= t('In a Symfony form, a collection field with <code>by_reference: false</code> calls the adder and remover for each change, which keeps the loaded collection.') ?></p>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/working-with-associations.html', 'Doctrine ORM: Working with Associations'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Add and remove the elements that changed instead of replacing a ManyToMany collection'),
];
