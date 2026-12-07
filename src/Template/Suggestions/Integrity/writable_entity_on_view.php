<?php

declare(strict_types=1);

/**
 * Template for an entity mapped on a database view without readOnly.
 * Context variables:
 * - entity: FQCN of the entity
 * - view: name of the view
 */

/** @var array<string, mixed> $context */
$entity = is_string($context['entity'] ?? null) ? $context['entity'] : 'App\\Entity\\PublishedArticle';
$view = is_string($context['view'] ?? null) ? $context['view'] : 'published_article';
$e = fn (mixed $s): string => htmlspecialchars(is_string($s) ? $s : '', ENT_QUOTES, 'UTF-8');
$short = substr($entity, (int) strrpos('\\' . $entity, '\\'));

ob_start();
?>
<?php echo suggestionHeader('Mark the entity read-only'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('%s is a view: a stored SELECT, not a table.', '<code>' . $e($view) . '</code>') ?>
    <?= t('A read-only entity is still loaded and queried as usual, but the unit of work never computes its changes, so a flush never writes to the view.') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before: a flush tries to UPDATE the view
#[ORM\Entity]
#[ORM\Table(name: '<?= $e($view) ?>')]
class <?= $e($short) ?>


// After: loaded and queried, never written
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: '<?= $e($view) ?>')]
class <?= $e($short) ?></code></pre></div>

<p><?= t('Keep the view out of the schema tool too, with <code>doctrine.dbal.schema_filter</code>, or the next migration diff tries to create a table with the same name.') ?></p>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/improving-performance.html#read-only-entities', 'Doctrine ORM: Read-Only Entities'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Mark an entity mapped on a database view as read-only'),
];
