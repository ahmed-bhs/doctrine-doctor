<?php

declare(strict_types=1);

ob_start();
?>
<?php echo suggestionHeader('Stop at the first matching row'); ?>
<div class="suggestion-content">
<div class="alert alert-info">
    <?= t('A count answers "how many". To know whether at least one row exists, read one row with a LIMIT 1: the database stops at the first match.') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before
return $this-&gt;users-&gt;count(['email' =&gt; $email]) &gt; 0;

// After
return null !== $this-&gt;users-&gt;createQueryBuilder('u')
    -&gt;select('u.id')
    -&gt;where('u.email = :email')-&gt;setParameter('email', $email)
    -&gt;setMaxResults(1)
    -&gt;getQuery()-&gt;getOneOrNullResult();</code></pre></div>

<p><?= t('The gain grows with the number of matching rows. When the condition is on a unique column, the count already stops at one row: you can leave it.') ?></p>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Read one row with LIMIT 1 instead of counting every row to know whether one exists'),
];
