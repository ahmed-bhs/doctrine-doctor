<?php

declare(strict_types=1);

/**
 * Template for a boolean column mapped as nullable.
 * Context variables:
 * - entity: FQCN of the entity
 * - field: name of the nullable boolean field
 */

/** @var array<string, mixed> $context */
$entity = is_string($context['entity'] ?? null) ? $context['entity'] : 'App\\Entity\\Quote';
$field = is_string($context['field'] ?? null) ? $context['field'] : 'accepted';
$e = fn (mixed $s): string => htmlspecialchars(is_string($s) ? $s : '', ENT_QUOTES, 'UTF-8');
$enum = ucfirst($field) . 'State';

ob_start();
?>
<?php echo suggestionHeader('Name the third state with an enum, or make the boolean required'); ?>
<div class="suggestion-content">
<div class="alert alert-info">
    <?= t('A nullable boolean has three states, and only two of them have a name.') ?>
    <?= t('Name each state with a backed enum, so the code says what NULL meant.') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before: true, false or null, and nobody knows what null means
#[ORM\Column(type: 'boolean', nullable: true)]
private ?bool $<?= $e($field) ?> = null;

// After: each state has a name
enum <?= $e($enum) ?>: string
{
    case Pending = 'pending';
    case Yes = 'yes';
    case No = 'no';
}

#[ORM\Column(enumType: <?= $e($enum) ?>::class)]
private <?= $e($enum) ?> $<?= $e($field) ?> = <?= $e($enum) ?>::Pending;</code></pre></div>

<p><?= t('If NULL never means anything, make the column required with a default instead: <code>#[ORM\Column(options: [\'default\' =&gt; false])] private bool $%s = false;</code>', $e($field)) ?></p>
<p><?= t('Either change needs a migration that turns the existing NULL rows into a real value.') ?></p>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/current/reference/basic-mapping.html', 'Doctrine ORM: Basic Mapping (enumType)'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Replace a nullable boolean with a backed enum, or make it required'),
];
