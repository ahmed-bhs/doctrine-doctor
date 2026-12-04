<?php

declare(strict_types=1);

/**
 * Variables provided by PhpTemplateRenderer::extract($context)
 * @var array<string, mixed> $context
 */
$orderByClause = (string) ($context['order_by_clause'] ?? 'ORDER BY id');
$originalQuery = (string) ($context['original_query'] ?? '');
$queryContext  = (string) ($context['query_context'] ?? '');
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');

$isBoundedArrayResult = 'array_result' === $queryContext
    && 1 === preg_match('/\bWHERE\b/i', $originalQuery);

ob_start();
?>
<?php echo suggestionHeader($isBoundedArrayResult ? 'Index the ORDER BY column or add a LIMIT' : 'Add a LIMIT or remove the ORDER BY'); ?>
<div class="suggestion-content">
<?php if ($isBoundedArrayResult) { ?>
<div class="alert alert-info">
    <?= t('The WHERE clause bounds the result today, but <code>%s</code> without LIMIT sorts every matching row.', $e($orderByClause)) ?>
    <?= t('The sort grows with the related data.') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Only the latest entries are needed: add a LIMIT
$qb-&gt;orderBy('h.occurredAt', 'DESC')-&gt;setMaxResults(100);

// All entries are needed: index the sort column after the filter column
#[ORM\Index(columns: ['entity_id', 'occurred_at'])]</code></pre></div>
<?php } else { ?>
<div class="alert alert-warning">
    <?= t('<code>%s</code> without LIMIT sorts every row the query returns.', $e($orderByClause)) ?>
    <?= t('Either only the first rows are used, or the sort is not needed.') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before
$qb-&gt;select('u')-&gt;from(User::class, 'u')-&gt;orderBy('u.createdAt', 'DESC');

// After: only the first rows are used
$qb-&gt;select('u')-&gt;from(User::class, 'u')-&gt;orderBy('u.createdAt', 'DESC')
   -&gt;setMaxResults(10);</code></pre></div>

<?php if (1 === preg_match('/\bWHERE\b/i', $originalQuery)) { ?>
<p><?= t('With a WHERE, a LIMIT alone can make the database walk the sort index and read most of the table to find the first matches. Index the filter column, then the sort column:') ?></p>
<div class="query-item"><pre><code class="language-php">#[ORM\Index(columns: ['author_id', 'created_at'])]</code></pre></div>
<?php } ?>

<p><?= t('If the order does not matter, remove the ORDER BY.') ?></p>
<?php } ?>

<?php echo suggestionDocLink('https://www.doctrine-project.org/projects/doctrine-orm/en/stable/reference/dql-doctrine-query-language.html#first-and-max-result-items-dql-query-only', 'Doctrine ORM First and Max Result Items'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => $isBoundedArrayResult
        ? t('Index the ORDER BY column or add a LIMIT before the related data grows')
        : t('Add a LIMIT when using ORDER BY, or remove the ORDER BY'),
];
