<?php

declare(strict_types=1);

/**
 * Template for an embeddable that validates in its constructor, which Doctrine skips on load.
 * Context variables:
 * - embeddable: FQCN of the embeddable
 */

/** @var array<string, mixed> $context */
$embeddable = is_string($context['embeddable'] ?? null) ? $context['embeddable'] : 'App\\Entity\\Email';
$e = fn (mixed $s): string => htmlspecialchars(is_string($s) ? $s : '', ENT_QUOTES, 'UTF-8');
$short = substr($embeddable, (int) strrpos('\\' . $embeddable, '\\'));
$var = lcfirst($short);

ob_start();
?>
<?php echo suggestionHeader('Validate the value when Doctrine loads it, too'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('Doctrine creates embeddables with <code>newInstanceWithoutConstructor()</code> and sets their properties directly.') ?>
    <?= t('The checks in the constructor of %s protect the values the code creates, not the values read from the database.', '<code>' . $e($short) . '</code>') ?>
</div>

<p><?= t('For a value stored in one column, a custom DBAL type calls the constructor on every load:') ?></p>
<div class="query-item"><pre><code class="language-php">// Before: the constructor is skipped on load
#[ORM\Embedded(class: <?= $e($short) ?>::class)]
private <?= $e($short) ?> $<?= $e($var) ?>;

// After: the type builds the value object through its constructor
final class <?= $e($short) ?>Type extends StringType
{
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?<?= $e($short) ?>

    {
        return null === $value ? null : new <?= $e($short) ?>($value); // throws on a bad row
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $value?-&gt;value;
    }
}

#[ORM\Column(type: <?= $e($short) ?>Type::class)]
private <?= $e($short) ?> $<?= $e($var) ?>;</code></pre></div>

<p><?= t('For a value spread over several columns, keep the embeddable and check it again in a <code>postLoad</code> callback of the entity that holds it.') ?></p>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/current/cookbook/custom-mapping-types.html', 'Doctrine ORM: Custom Mapping Types'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Validate an embeddable when Doctrine loads it, since its constructor is skipped'),
];
