<?php

declare(strict_types=1);

/** @var array<string, mixed> $context */
$tables = array_map(strval(...), (array) ($context['tables'] ?? []));
$e = fn (?string $s): string => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');

ob_start();
?>
<?php echo suggestionHeader('Move each OR branch into an IN subquery'); ?>
<div class="suggestion-content">
<div class="alert alert-warning">
    <?= t('The OR mixes conditions on %s. The database first builds every combination of the joined rows, then tests the OR on each one.', implode(', ', array_map(static fn (string $table): string => '<code>' . $e($table) . '</code>', $tables))) ?>
    <?= t('In <code>d.id IN (subquery)</code>, each condition filters its own table with its index and returns a short list of ids.') ?>
</div>

<div class="query-item"><pre><code class="language-php">// Before
$qb-&gt;select('d')-&gt;from(Document::class, 'd')
   -&gt;leftJoin('d.shares', 's')
   -&gt;leftJoin('d.team', 't')-&gt;leftJoin('t.members', 'm')
   -&gt;where('s.user = :user OR m.id = :user'); //!

// After
$sharedWithUser = $em-&gt;createQueryBuilder()
   -&gt;select('IDENTITY(share.document)')-&gt;from(DocumentShare::class, 'share')
   -&gt;where('share.user = :user')
   -&gt;getDQL();
$teamOfUser = $em-&gt;createQueryBuilder()
   -&gt;select('teamDocument.id')-&gt;from(Document::class, 'teamDocument')
   -&gt;join('teamDocument.team', 'team')-&gt;join('team.members', 'member')
   -&gt;where('member.id = :user')
   -&gt;getDQL();

$qb-&gt;select('d')-&gt;from(Document::class, 'd')
   -&gt;where($qb-&gt;expr()-&gt;orX(
       $qb-&gt;expr()-&gt;in('d.id', $sharedWithUser),
       $qb-&gt;expr()-&gt;in('d.id', $teamOfUser),
   ))
   -&gt;setParameter('user', $user);</code></pre></div>

<p><?= t('A row is kept once at most, so no DISTINCT is needed. Joins to a single row, such as a ManyToOne, can stay in the main query.') ?></p>
<p><?= t('In native SQL, a UNION of one query per branch works too: keep the primary key in the SELECT, or UNION merges identical rows.') ?></p>

<?php echo suggestionDocLink('https://pganalyze.com/docs/query-advisor/insights/late-join-filter-with-or', 'pganalyze: Late Join Filter with OR'); ?>
</div>
<?php
$code = ob_get_clean();

return [
    'code' => $code,
    'description' => t('Move each OR branch into an IN subquery so each table is filtered with its index before the join'),
];
