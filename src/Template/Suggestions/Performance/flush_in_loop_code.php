<?php

declare(strict_types=1);

/**
 * Template for flush() on each turn of a loop in a method that never clears the EntityManager.
 * No context variable.
 */
ob_start();
?>
<?php echo suggestionHeader('Clear the EntityManager as the loop goes'); ?>
<div class="suggestion-content">
<p><?= t('Flush every N rows, then clear() so the next rows start from an empty unit of work:') ?></p>
<div class="query-item"><pre><code class="language-php">foreach ($rows as $i =&gt; $row) {
    // ...
    if (0 === ($i + 1) % 100) {
        $em-&gt;flush();
        $em-&gt;clear();
    }
}
$em-&gt;flush();
$em-&gt;clear();</code></pre></div>

<p><?= t('When each row must be saved on its own (one external call per row), keep the flush and add clear() after it. Entities loaded before clear() are detached: load again the ones used after it.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code'        => $code,
    'description' => t('Flush in batches and clear() the EntityManager inside the loop'),
];
