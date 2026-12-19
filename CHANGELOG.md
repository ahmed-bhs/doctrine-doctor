# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.27.2] - 2026-12-19

### Added

- **A bookmark to turn Doctrine Doctor on or off**: Firefox removes an unsigned extension on each restart. The bookmark in `browser-extension/README.md` sets the same cookie, for a year, in any browser.
- **Platform tests on MariaDB** in CI, next to MySQL and PostgreSQL.

### Fixed

- **LEFT JOIN on a NOT NULL relation: the result changed with the cache**. To know whether the foreign key may be empty, the check took the first entity with an association to the joined table and a column of the same name. Many entities hold a `user_id`, some nullable, some not, and the first one depended on the order the mapping was loaded in. On a real project the same pages gave 154 issues with a cold cache and 107 with a warm one. Only the table the ON clause starts from is now read, and both give the same issues.

### Changed

- **The capsule of the browser extension in the profiler**: the toolbar and the menu show it as a line icon, which takes the colour of the state like the other Symfony icons. The panel title shows it flat with a shadow, in colour when Doctrine Doctor ran for the request, grey when it was off. The README and the documentation use the same capsule as logo.
- **Browser extension 1.1.0, ready for addons.mozilla.org**: it asks for access to a site on the first click there, not to every site at install, and `tabs` becomes `activeTab`. The cookie now lasts a year, so Doctrine Doctor stays on after a restart. The README tells how to publish a version.
- **Missing index check reads boolean columns from the mapping**: it asked the database for the columns of each table, on each request, only to skip the boolean ones. The mapping already knows them, the database is still read for a table that is not mapped. On 556 real pages, analysis went from 24.6 ms to 13.9 ms per page, with the same issues.
- **Cursor pagination check skips the queries it cannot concern**: a query without `LIMIT` or `ORDER BY` is left before it is parsed.
- **Parsed SQL is kept on disk between requests**: parsing a query costs about 3.4 ms, and the ORM sends the same SQL on every page. The statements are kept in `var/cache/<env>/doctrine_doctor/sql/`, one folder per version of the SQL parser, at most 2 000 queries, the oldest going first. On 109 real pages, parsing went from 13.5 ms to 0.3 ms per page once the queries were seen, with the same results.

## [2.27.1] - 2026-12-18

### Fixed

- **CI of 2.27.0**: `CaughtExceptions` moves to `Utils` so the platform strategies may use it (Deptrac), the configuration reference is regenerated, and a short variable is renamed (PHPMD).

## [2.27.0] - 2026-12-18

### Added

- **flush() in a loop, seen in the source**: the runtime check only sees what a profiled request runs, so commands and workers were never checked. The new `flush_in_loop_code` check reports a method that flushes on each turn of a loop and never calls clear() or detach() (each flush then re-checks every entity loaded so far). A flush under an "every N rows" condition is left alone. Commands are warnings, other code is info. On a real project it found 8 commands, one of them flushing once per user after loading them all.

- **A counter read, changed in PHP and written back**: `$user->setLoginFailure($user->getLoginFailure() + 1)` then flush() loses one change when two requests run it at the same time. The new `counter_updated_in_php` check finds it in the source, skips methods that take a lock, and suggests one atomic UPDATE (one UPDATE with a WHERE when it runs in a loop). On a real project it found 5, among them the failed-login counter.

- **A QueryBuilder condition dropped by the next `where()`** (`QueryBuilderConditionReplaced`, CI). `where()` and
  `having()` replace the conditions set before them, so `->where('e.enabled = 1')->join(...)->where('p.id = :id')`
  counts disabled rows too. Followed in one call chain and in the statements of one block; a branch, a new builder
  or a `resetDQLPart()` starts over. Found on a real application, where it was the only report.
- **An OFFSET page sorted on columns that do not identify a row** (`offset_pagination_without_tiebreaker`, reported by
  `CursorPaginationWithoutTiebreaker`). Rows that tie on the sort can change order between two pages: one is shown
  twice, another never. Reported from the second page on, when the ORDER BY, joined columns included, holds no unique
  column of the main table. The suggestion adds the id at the end of the sort.

- **An analyzer that catches an exception and goes on now says so.** 83 catch blocks of the analyzers returned an
  empty result without a trace: a broken analyzer only reported less. They now record what they catch, shown under
  "Analyzer Errors" in the profiler debug section (filled for the first time) and, with `-v`, by
  `doctrine:doctor:analyze` on the error output. Each entry names where it was caught, the exception and how often.

### Changed

- **The version-field issue names what it saw**: "Lost Update Risk on Job: priority" with the columns written and why (updated N times, in a transaction, or locked FOR UPDATE), instead of "X entity has no version field for concurrency control".

- **The trace underlines the call, not the rest of its line.** `foreach ($query->getResult() as $user) {` underlined
  everything after `getResult`. A magic finder such as `findOneByToken()` and a `count()` that loads a collection are
  underlined too; they were not found.
- **The trace shows what repeats the query when no loop is written.** A callback given to `map()`, `array_map()`,
  `filter()` and the like is marked as the loop, and a form option such as `choice_label` or `choice_attr` as called for
  each choice.
- **A missing version field points to the code that writes the entity.** The finding had no trace.
- **A LIKE finding marks the LIKE filter only**, not every condition of the query. All of them are still marked when
  none is written with LIKE.

### Fixed

- **A chain of collections is not a cartesian product**: user → posts → comments returns each comment once, the rows add up. "Cartesian Product" now needs two collections where neither hangs below the other (a user's posts and orders). The message names the associations (`organisationsVacation, organisationsWatch`) rather than the tables. On a real project 4 of the 8 reported queries were chains.

- **Joins that only filter are not eager loading**: "Excessive Eager Loading" and "Over-Eager Loading" count only the joined tables the SELECT reads. A query that joins three collections to filter its roots and selects only the roots loads nothing more, and Doctrine hydrates each root once.
- **A short list shown whole is not a missing LIMIT**: an ORDER BY query that returns at most 50 rows under the time threshold is left alone (a select of a dozen roles needs its sort and no LIMIT). The message of the others gives the rows returned.

- **LEFT JOIN on a NOT NULL relation that the database already runs as an INNER JOIN**: when the WHERE requires a column of the joined table (outside any OR or IS NULL group), or a later INNER JOIN goes through it, the rows without a match are already dropped and changing the keyword gains nothing. 6 of the 17 such queries of a real project are no longer reported.

- **Timestamps named `creationDate` and untyped date properties**: a nullable `creationDate` is reported like `createdAt`, and a property without a type or typed `DateTimeInterface` on a `datetime` column is reported as mutable, since Doctrine hydrates a DateTime. 16 fields of a real project were missed.

- **SQL injection: a stored procedure call is SQL, a text is not.** `prepare('CALL analyse_debit(' . $id . ')')` was
  not reported, `CALL` was not a known keyword. And `$query .= ' sur ' . $name` was reported in any method calling
  something named `query()` or `prepare()`: appending a variable now counts only when the text or the variable holds
  SQL, and keywords must be whole words (`selected` and `updatedAt` are not SQL). On a real application, 68 of 89
  methods reported built text, not SQL.

False positives found by running the analysis on every request of a real application's Behat suite.

- **A missing index is checked on the right table.** Every WHERE column was taken for a column of the FROM table, so a
  filter on a joined table reported an index that already existed, or named the wrong table. Each column is now checked
  against the table its alias points to. Boolean columns are no longer reported: the optimizer scans rather than use an
  index on two values.
- **Setting a column to NULL is not a NULL comparison.** `UPDATE ... SET col = NULL` (what Doctrine flushes when an
  association is removed) was reported, and so was `col IS NULL OR col = :value`, whose NULL case is the `IS NULL`.
- **`NOT IN (SELECT id ...)` is not reported.** A subquery that selects a NOT NULL column of its own table, a primary
  key most of the time, never yields NULL. A column read through a LEFT JOIN is still reported.
- **The bundle's own queries are not analysed.** Schema introspection run while the profiler collects was reported as
  an N+1, a repeated query or an ORDER BY without LIMIT when a test drove the kernel.
- **The UniqueEntity lookup is not unordered pagination.** Its `LIMIT 2` only asks whether another row exists.
- **A cartesian product risk counts collections only.** A OneToOne and a `findOneBy()` in a loop were counted as
  collections of the parent.
- **One `find()` per table is not an inefficient entity loading.** Two loads by id on two tables were reported: a
  request loads the entities it works on. Only a table loaded by id again and again is reported.
- **The `doctrine-doctor-issues` tool is found by AI Mate 0.13 and later**, which discover `#[MateTool]` instead of
  `#[McpTool]`. Both are declared.
- **A large Twig template is found again in the trace.** Its compiled file copies the template source, and reading
  it exhausted the regex engine: the trace stopped at the controller that renders it.

## [2.26.0] - 2026-12-17

### Changed

- **The trace shows the code in cause.** It listed every call as JSON. It now opens on the line that runs the query,
  with the exact call underlined, and the lines that cause the finding even when they are far above: the variable the
  query is built in is followed to the `join()`, `where()` or `orderBy()` calls, also in another class, a trait or the
  caller, and an N+1 shows its loop. A finding about one join shows that join only. Callers take one line
  each; the full trace is last. A query run by a Twig template points to the template, not to its compiled PHP.
- **Queries are quicker to read.** The column list is folded, so FROM, JOIN and WHERE come first; the join the finding
  is about stands out; a long list of parameters takes one line. Each query shows its time and row count, can be copied,
  and is numbered when there are several.

### Fixed

- **The fixes for too many JOINs, lazy loading and N+1 use your code.** They showed an `Order` and its `customer`, or
  `e.relation`. They now name your entities and associations, and put each collection in its own
  query. The association is also read in Twig templates.
- **The trace points to the query, not to an entity.** LEFT JOIN on a NOT NULL relation showed the entity class instead
  of the code that runs the query. Findings about a mapping no longer name a `__construct()` they have nothing to do with.
- **The bundle is never taken for application code.** Installed outside `vendor/`, its row counter was the first
  "application" line of every trace, which misled `exclude_paths` and the location of findings.
- **The ORM version shows when the bundle is not in `vendor/`.** The panel said "N/A" when the bundle was mounted or
  symlinked from another folder. The version now comes from Composer instead of a guessed `composer.lock` path.
- **Every finding about a query shows it.** The "Queries" button was missing on over-eager loading, unused JOIN, LEFT
  JOIN with IS NOT NULL, aggregate over a JOIN, comparison with NULL, division by zero, full entity loading, unclosed
  transaction and missing version field. They are still grouped as before.

## [2.25.1] - 2026-12-16

### Changed

- **The Ugly OR is named again.** The issue reads "Ugly OR Across Joined Tables", and its suggestion circles the
  line with the OR.

## [2.25.0] - 2026-12-16

### Added

- **Hand-written notes in the suggestions.** The Before tab circles in red the line that causes the problem, the
  After tab circles in green the line that does the fix. A template can name that line with a trailing `//!`,
  which never shows in the panel, the CLI or copied code.

### Changed

- **A calmer suggestion panel.** A curved arrow leads from the fix button to the open suggestion, a dotted rail
  runs along it, and Export JSON is a flat button with an icon.

## [2.24.1] - 2026-12-16

### Fixed

- **CI back to green.** The DBAL 3 check for a public `getServerVersion()` uses reflection, two classes are back
  under the complexity limit, and the configuration reference lists `activation_cookie`. No behaviour change.

## [2.24.0] - 2026-12-16

### Added

- **On only when you ask for it.** `activation_cookie: DOCTRINE_DOCTOR` limits Doctrine Doctor to requests that
  carry that cookie; the others are not recorded or analyzed. A browser extension (Firefox and Chrome, in
  `browser-extension/`) toggles the cookie for the current site from the toolbar.
- **Can be loaded from outside `vendor/`.** The Twig templates are found next to the bundle, not at
  `vendor/ahmed-bhs/doctrine-doctor`.

- **Hint when call traces are off.** The panel says when no query carries a backtrace and names the option to
  turn on (`doctrine.dbal.profiling_collect_backtrace: true`), instead of silently hiding the Trace button.

### Changed

- **Before/After as one block.** A Before | After toggle shows one side at a time, full width, with a light red or
  green tint; its caption sits next to the toggle instead of above the code.
- **Code colours follow the Symfony docs** (GitHub light and dark themes), and inline code in the text is a soft
  rounded chip.
- **Every table, column, class, field and SQL fragment in a description is a code chip**, in English and French.
  `Class::$field` and `method()` form one chip, and counts stay plain text.
- Rounder fix header, the type badge rounds only the card's corner, a neutral grey for cards in dark mode, a
  shorter arrow from the button to the fix.
- The "Ugly OR Across Joined Tables" issue is now "OR Across Joined Tables".
- French texts say "hydratation" instead of the anglicism "hydration".
- README screenshot shows the current panel.
- **Thresholds say what they do.** "(threshold: 4)" read as "still fine at 4" while the issue fires at 4. Texts now
  say "flagged from 4" (`>=`) or "flagged above 100" (`>`), and the eager-loading text explains why it fires early:
  dev data rarely shows what extra JOINs cost in production.

### Fixed

- **The panel crashed with a 500** when Doctrine Doctor was off for a request (`enabled: false` or no activation
  cookie). It now says it did not run, and which cookie was missing.
- **The "N similar" badge icon was invisible** (white on white). It now takes the text colour and shows two
  stacked copies instead of a question mark.
- Two naming-convention descriptions (foreign key, index) had no French translation; a dead key and two duplicated
  keys were removed from the French catalogue.
- The bundle no longer calls its own deprecated `IssueFilter::bySeverity()`; the test suite runs without
  deprecations.
- Docs site: `addressable` 2.10.0 fixes 14 Dependabot alerts in `docs/Gemfile.lock`.
- **Database version showed N/A** when the analysis runs on profile view: the version is now read during the
  request, while the connection is open. Long versions (`12.0.2-MariaDB-ubu2404`) are shortened, the full string
  is in the tooltip.

## [2.23.0] - 2026-12-16

### Added

- **Works on doctrine/doctrine-bundle 2.14+ and DBAL 3.** Projects still on doctrine-bundle 2, DBAL 3.10 and ORM 3.3
  can install it. The row counter and server version lookup accept both DBAL APIs, and MariaDB is no longer
  reported as MySQL on DBAL 3. Analyzers that need DBAL 4.3 or ORM 3.4 features turn themselves off. Under DBAL 3,
  several flushes in one transaction are only seen with `use_savepoints: true`. The test suite passes on both
  stacks, against real MariaDB 10.11 and PostgreSQL 16.

### Changed

- **Lighter panel type.** Card and fix titles, the active tab and buttons use a medium weight instead of semibold,
  which rendered as bold with fonts that ship no semibold. Badges and counts keep their weight.
- **The result under a code example** ("1 query instead of 141") gets a small icon in the line-number column, and
  its text lines up with the code.
- **Sharper README screenshot**, rendered at double density.

## [2.22.3] - 2026-12-16

### Changed

- **Clearer repeated lookup text.** It names the column and says it is neither the id nor a foreign key.

## [2.22.2] - 2026-12-16

### Changed

- **Suggestions read as one piece.** A thin dotted rail runs from the fix header down the explanation, the
  Before/After code and the closing note, with an even 12px rhythm between them. The explanation matches the issue
  text above it. Before and After sit side by side again, with a discreet scrollbar shown on hover for long lines.
  Tab icons, labels and counts are centred on one line, and tab labels are no longer cut.

## [2.22.1] - 2026-12-16

### Changed

- **Profiler panel polish.** Lower tabs, filters and card buttons with no shadows. The fix button comes last, and a
  small hand-drawn arrow leads from it to the open suggestion, whose badge and title share one frame. Before/After
  labels and the note under a code example sit inside the code surface, with a thin separator. Softer dark
  accents, readable titles in dark mode, and the README screenshot refreshed.

## [2.22.0] - 2026-12-16

### Added

- **A count used to ask "is there one?"** (`CountInsteadOfExists`, CI). `$repository->count(['email' => $email]) > 0`,
  or a `COUNT()` query compared with 0: the database counts every matching row when the first one answers. The
  suggestion reads one row with a LIMIT 1. Counts compared with another number are left alone.
- **A HAVING condition that belongs in WHERE** (`HavingWithoutAggregate`, profiler). `groupBy('p.category')` with
  `having('p.category = :category')` reads and groups every row before dropping groups; in WHERE the condition
  filters the rows first, with an index. Only conditions on grouped columns, in a HAVING without OR, are reported.

### Changed

- **Profiler panel finish.** Calmer summary bar (plain numbers, no colored blocks), rounded filters, light
  severity badges without emoji, sentence-case action buttons, and numbers in descriptions shown in bold instead of
  code boxes. The queries button gets a database icon. Suggestions read as a plain paragraph above neutral code
  surfaces with no frame around them: only the issue card keeps a border. Before and After are a colored word and a
  caption above each code block, side by side when they fit, with line numbers. Category tabs are underlined
  instead of boxed, with stroke icons like the card buttons. Dark mode checked.
- **Explanations in code examples read as captions.** A prose comment that starts a line of a suggested example
  becomes a caption above the code, or a note under it, translated like the rest of the panel.
- **Eager loading suggestion rewritten.** Five generic options, one of them calling a method Doctrine does not have,
  become one short example: join only what the page shows, or read a DTO. The suggestion states the join count
  instead of a query time of 0 ms.
- **Full entity load suggestion shortened.** Four option blocks and two lists become one Before/After with a DTO
  and three one-line alternatives: arrays, a single column, or partial objects with their lazy-load caveat.

## [2.21.0] - 2026-12-13

Five new checks, picked by comparing Doctrine Doctor with the open-source SQL linters (SOAR, pt-query-advisor,
sqlcheck, QueryAudit, pglinter, Squawk, splinter). We kept the ones that make sense for a Doctrine project, and skipped
the ones Doctrine Doctor already had.

### Added

- **A ManyToMany collection rewritten at every save** (`CollectionDeleteReinsert`, profiler). Writing
  `$this->tags = new ArrayCollection($tags)` in a setter, or calling `clear()` and then adding the tags back, makes
  Doctrine forget which rows already exist. On flush it deletes every row of the join table for that owner and
  inserts them all again, one INSERT per row, even when a single tag changed. The suggestion shows the same setter
  written to change the loaded collection in place, so only the rows that differ are written.
- **An index you declared twice without knowing it** (`RedundantIndex`, CI). `#[ORM\Index(columns: ['customer_id'])]`
  next to an index on `(customer_id, status)`, or an index on the primary key or a unique column: the database can
  already use the other one, but it still updates both on every write. The check reads the schema Doctrine
  actually generates, so it does not report the duplicates DBAL already merges.
- **An UPDATE or DELETE that hits the whole table** (`WriteWithoutWhere`, profiler). Most often a QueryBuilder that
  adds its WHERE only when a filter is given: an empty filter then deletes or updates every row. Critical for a
  DELETE. The suggestion stops early on an empty filter.
- **An IN list with thousands of values** (`LargeInList`, profiler). `IN (:ids)` with a large array gives one
  placeholder per value. Past 65,535 parameters, PostgreSQL and MySQL or MariaDB native prepares refuse the query.
  The suggestion fetches the ids in a subquery, or sends them in batches.
- **`ORDER BY RAND()`** (`OrderByRandom`, profiler). The database sorts every matching row to keep a few, however
  small the LIMIT. The suggestion reads from a random position with the index.

All five are on by default and can be turned off in the configuration, like every other analyzer.

## [2.11.0 to 2.20.1] - 2026-09-26 to 2026-12-07

Changes released across versions 2.11.0 to 2.20.1, not yet split by version.

### Added

- `BulkWriteOnLoadedEntities` (profiler): a DQL bulk or native UPDATE/DELETE on a table whose entities the request
  already loaded. The identity map keeps the old values, and a later flush can write them back. Writes by identifier,
  as the unit of work does them, and Gedmo Tree shifts are left alone.
- `EmbeddableConstructorValidation` (CI): an embeddable that validates in its constructor, which Doctrine skips when it
  loads it. The suggestion moves a one-column value to a custom DBAL type.
- `NullableBoolean` (CI): a boolean column mapped as nullable, a third state nothing names. The suggestion uses a backed
  enum, or a required boolean with a default.
- `WritableEntityOnView` (CI, `--with-database`): an entity mapped on a database view without `readOnly: true`.
- `CursorPaginationWithoutTiebreaker`: cursor pagination sorted on a column that does not identify a row
  (`WHERE created_at < ? ORDER BY created_at DESC LIMIT 50`). Rows sharing the same value at a page boundary are
  skipped by the next page, or shown twice. The suggestion adds the id last in the ORDER BY and in the cursor, and
  notes that ORM 3.7 `CursorPaginator` does not add it by itself. Uniqueness is read from the Doctrine mapping.
- `OrAcrossJoinedTables` ("ugly OR"): a WHERE whose OR branches filter different joined tables (`s.user_id = :user OR m.id = :user`).
  The database can only test it on joined rows, so no index narrows the join first. The suggestion moves each branch
  into an `IN` subquery. Queries under `min_execution_time_ms` (10) are skipped, and the issue is critical from
  `critical_execution_time_ms` (100).
- `MissingIndex` reports an index that is used but whose rows the WHERE mostly discards (MySQL and MariaDB, `filtered`
  at or below `inefficient_index_max_filtered_percent`, 10% by default), with a composite index on the filtered columns.
- French translation: `locale: fr` shows the profiler panel, the `doctrine:doctor:analyze` command, the issue titles
  and descriptions and the suggestions in French. English stays the default and the fallback for a missing text. The
  translations live in `translations/fr.php`; code examples are not translated.
- `NPlusOneSql` tells an identical query from an N+1: the same SQL with the same parameters, run several times in one
  request (a Twig function called in a loop, a service called from several templates), is now reported as
  `Identical Query Repeated`, with the advice to keep the result for the request. An IN (...) cannot replace it.
- `MissingSoftDeleteFilter` (static): an entity deleted by setting `deletedAt` (or an `isDeleted` flag) while no SQL
  filter is enabled to hide those rows, so every query that forgets the condition shows deleted records.
- `EntityManagerUsedAfterFailure` (static): a caught failed `flush()` followed by more work on the same EntityManager,
  in the catch block or in the next turn of a loop. A failed flush closes the EntityManager.
- `CollectionCountedInPhp` (static): `count($customer->getOrders())`, `->count()` or `->isEmpty()` on a to-many
  collection that is not EXTRA_LAZY, which loads the whole collection to return a number.
- `AggregateInPhp` (static): a method that loads entities and adds up a getter in PHP (`$total += $o->getTotal()` in
  a loop, `array_sum(array_map(...))`), where `SUM()` returns one row.
- **Migration analyzers**, active when `doctrine/migrations` is installed:
  - `MigrationState` (with `--with-database`): migrations that exist but were not executed, or, when every migration
    has run, a mapping that differs from the database. The finding counts the statements and says when some of them
    drop a table or a column, so that a migration generated from the diff would delete data.
  - `RiskyMigration` (static): a migration whose `up()` drops a table or a column, that changes the schema without a
    `down()`, or that uses the ORM (repositories, `persist()`, `flush()`…).
- `FilteredFetchJoin` (critical, profiler): a to-many collection fetch-joined and filtered in WHERE, such as
  `->select('p', 'productTaxon')->innerJoin('p.productTaxons', 'productTaxon')->andWhere('productTaxon.taxon = :c')`.
  Doctrine hydrates the collection with the matching rows only and keeps it incomplete for the rest of the request.
  Grouped queries and translations joined for one locale are left out.
- **Three analyzers that read the application code** (`analysis.source_dirs`, `src` by default) next to the mapping:
  - `EntityManagerInService` (info): an application class receives the EntityManager in its constructor, so its
    logic depends on Doctrine. Repositories, Doctrine listeners and classes whose namespace contains one of
    `excluded_namespaces` (`Repository`, `Infrastructure`, `Persistence`, `Doctrine`, `DataFixtures`, `Migrations`…)
    are left out. The finding names the repositories the class reaches through `getRepository()`.
  - `UnusedInverseSide` (info): the inverse side of a to-many association is never read outside its entity (no
    getter, adder or remover call, no DQL path, no criteria key). The suggestion keeps only the owning side and shows
    the arbitrary DQL join that works without it.
  - `CollectionFilteredInPhp` (warning): `$entity->getItems()->filter(...)` loads the whole collection to keep some
    elements, where `matching()` with a Criteria filters in SQL. The methods are configurable (`methods: [filter]`).
- `FlushInEventListener` also checks entity listeners (`#[AsEntityListener]`, `#[ORM\EntityListeners]`) and listeners or
  subscribers of the event manager (`#[AsDoctrineListener]`), not only lifecycle callbacks of the entity. A `flush()` in
  `postFlush` gets its own message: Doctrine dispatches `postFlush` before it clears the unit of work, so the nested
  flush replays the collection deletions of the previous one and many-to-many links cleared then added again are lost.
- **`doctrine:doctor:analyze` reports findings like PHPStan.** Findings are grouped by file and sorted by line: the location comes from the class, field or method the analyzer reports (fully qualified or short class names, or the issue title as a last resort) or from the first application frame of the backtrace, relative to the project directory. Each row shows the severity, the title, the first sentences of the description and the finding ID; `--show-suggestion=<id>` still prints the fix.
- **Baselines for existing projects.** `--generate-baseline[=file]` writes every current finding to `doctrine-doctor-baseline.json`; `--baseline=file` ignores them, reports how many were ignored, and notes baseline entries that no longer match. The command then fails only on new findings.
- **`--error-format=table|github|json`.** `github` prints workflow annotations with file and line; `table` prints them too when `GITHUB_ACTIONS=true`, so findings show up on the pull request diff. `json` prints totals and findings with their location.

- **Analysis no longer blocks the profiled request outside php-fpm.** Analysis ran in `collect()` whenever `fastcgi_finish_request()` was missing, so on Apache mod_php, FrankenPHP worker mode, RoadRunner or Swoole every request waited for it: a datatable request with 149 queries passed `max_execution_time` (30 s) under Xdebug. The new `profiler.analysis_timing` option (`auto`, `request`, `after_response`, `on_view`) adds an `on_view` mode, used by `auto` outside php-fpm and the CLI: the request only stores its queries, and the analysis runs when the profile is opened in the web debug toolbar, which loads asynchronously after the page, or in the profiler. Results go to `%kernel.cache_dir%/doctrine_doctor/analysis`: a profile loaded from the storage cannot be serialized again (Symfony's `FormDataCollector::__serialize()` assumes live data), so stored profiles are never rewritten. Verified on Apache mod_php with Xdebug: the profile is pending after the request and analyzed when `_wdt` loads.
- **`doctrine:doctor:analyze-profile <token>...` runs a pending analysis from the CLI.** The AI Mate tools read profiles without the application, so `doctrine-doctor-issues` now reads stored results and runs this command for profiles that were never opened; the profiler formatter reports `analysis_pending` with a hint instead of an empty issue list.
- **`enabled` accepts an env var as a runtime switch.** `enabled: '%env(bool:DOCTRINE_DOCTOR_ENABLED)%'` keeps the services registered and reads the value on every request, so the bundle can be turned on and off without `cache:clear`.
- **`BulkInsertAnalyzer` recommends DBAL for imports that insert rows one by one.** The ORM writes one `INSERT` per persisted entity, so an import of hundreds of rows costs hundreds of round trips. When at least `bulk_insert.threshold` (default 100) single-row `INSERT` statements target the same table, the analyzer suggests a chunked multi-row `INSERT` through `Connection::executeStatement()`. For a mapped entity it lists what DBAL would bypass, read from the metadata: lifecycle callbacks, entity listeners, and identifiers generated by `IDENTITY` or sequences. Statements that already insert several rows, or `INSERT ... SELECT`, are not reported. An integration test runs it on the SQL of a real `flush()` of 150 entities and on the same rows written with DBAL batches.
- **`ImplicitTypeConversionAnalyzer` detects integer-bound DQL parameters on text columns.** DQL infers a parameter's binding type from its PHP value, so `->setParameter('code', 123)` on a `string` column binds an integer, and MySQL and MariaDB then read every row instead of looking the value up in the index (checked with `EXPLAIN` for emulated and native prepares). `QueryData` now keeps the binding types recorded by Symfony's `DoctrineDataCollector` (as the `ParameterType` case name, since `json_encode()` rejects the pure enum in the profiler export), and the analyzer maps each positional `?` to its type. `findBy()`, which binds the mapped column type, is not reported. An integration test runs the queries through Symfony's debug middleware and data collector, as the profiler does.
- **`MySQLCollationAnalyzer` now reports view columns incompatible with the connection collation.** The analyzer covered the database default, base tables and foreign key columns, but its table query filters on `TABLE_TYPE = 'BASE TABLE'`, so views were never examined — a schema whose tables are uniformly correct reported clean while a view column silently held a different collation. A `CREATE VIEW` statement freezes the session collation into the literals of its definition, so a view created from a connection using `utf8mb4_general_ci` bakes that collation into every `IF(...)`, `CONCAT(...)` and `IFNULL(...)` result column it defines. When the application later compares such a column against a literal of its own connection collation, both operands carry the same coercibility, MySQL has no rule to arbitrate between them, and the query fails outright with error 1267 (_Illegal mix of collations_) rather than degrading. The new check joins `information_schema.COLUMNS` against `information_schema.VIEWS` and reports columns whose collation differs from `@@collation_connection`, at critical severity, naming each view and column and pointing at the two available fixes: recreating the view from a connection using the application collation, or pinning the literals with an explicit `COLLATE`, which raises their coercibility and makes the definition independent of the session that created it.
- **Only same-character-set differences are reported.** The check compares `CHARACTER_SET_NAME` against the charset of `@@collation_connection` and skips anything outside it. Across character sets MySQL converts implicitly and never raises 1267, so the `utf8mb3_general_ci` columns that `DATE_FORMAT()` returns inside an otherwise `utf8mb4` view are correctly left alone — without that filter they would be reported on every schema that formats a date in a view, which is the common case and never a defect. Verified against a real MariaDB 10.11 schema: the query returns nothing on a healthy database, and returns the offending column on a view deliberately recreated under `utf8mb4_general_ci`, where the same comparison does raise 1267.
- **Detection is runtime, not structural.** The finding is expressed against the collation the application actually connects with rather than against the database default, because the two can legitimately differ and it is the connection that determines whether a given view raises 1267. This also covers the case no application-side configuration can prevent: `mysqldump` reissues each view wrapped in the `SET collation_connection` in force when it was first created, so restoring a dump reintroduces the mismatch regardless of how the target application is configured.
- **Platform tests against real MySQL and PostgreSQL servers.** The platform-specific Configuration analyzers and `OverprivilegedDatabaseUserAnalyzer` only ran against mocks or SQLite, and the MySQL/PostgreSQL connection helpers in `PlatformAnalyzerTestHelper` were unused. `tests/Integration/Platform` now runs every one of them on both servers, and checks their detections against conditions the tests set up themselves (a MyISAM table, a `utf8mb3` table, a table collation, the session `sql_mode`, `statement_timeout` and `idle_in_transaction_session_timeout`). The tests are skipped when no server is reachable; a new `Platform Tests` CI job provides MySQL 8.4 and PostgreSQL 16 and fails if they are skipped. They were run locally against MariaDB 10.11 and PostgreSQL 16.

### Changed

- `CartesianProduct` also counts a collection INNER JOINed with its columns selected (a fetch join): it multiplies the
  rows like a LEFT JOIN. An INNER JOIN that only filters is still left out.
- Suggestions: `ORDER BY` + `LIMIT` on a filtered query now comes with an index on the filter column then the sort
  column, a composite missing index tells the column order, and the slow query suggestion lists what to look for in
  `EXPLAIN ANALYZE`.
- The table report shows each finding like PHPStan: the type after 🪪 (the identifier to search for or to disable),
  and the fix after 💡 with the `--show-suggestion` option that prints it in full.
- **Findings and suggestions are short and plain.** Each suggestion shows an imperative header, one or two sentences built from the measured facts, one Before/After code block, at most one alternative and the documentation link (the templates went from 8,319 to about 5,200 lines). Descriptions are one fact sentence and one consequence. Emoji, BAD/GOOD banners, invented percentages and inflated wording are gone, and examples that used APIs removed from ORM 3 (`PARTIAL`, `useResultCache()`) were rewritten. The rules live in `docs/rules/messages.md`; `MessageStyleTest` rejects emoji and templates over 90 lines. Titles lost their severity words (for example `Dangerous cascade="all" Detected` is now `cascade="all" on Association`), so finding IDs from earlier versions change: regenerate baselines after upgrading.

- **Finding IDs no longer depend on the description.** They hash the type, the title and the location anchor (class, field, method or file). Descriptions can quote values that differ between a laptop and CI, such as a database user, which made the same finding look new in CI.

- **`DoctrineDoctorDataCollector` takes an `AnalysisTiming` instead of `$deferAnalysisToLateCollect`.** The bool covered two of the four timings; pass `AnalysisTiming::AfterResponse` for `true` and `AnalysisTiming::Request` for `false`. The bundle wires the collector itself, so only code constructing it by hand is affected.
- **`BulkOperationAnalyzer` and `DTOHydrationAnalyzer` suggestions offer DBAL where it fits.** `BulkOperationAnalyzer` told users to replace repeated `UPDATE`/`DELETE` statements with a bulk operation, but its template only showed `flush()` and `clear()`, which still sends one statement per entity. The suggestion now leads with one set-based statement matching the detected kind, in DQL or through `Connection::executeStatement()`, states what it bypasses (callbacks, listeners, cascades, stale loaded entities), and keeps flush and clear in batches as the ORM option. Its title no longer speaks of a memory leak. The DTO hydration suggestion adds plain rows through `fetchAllAssociative()` for reports that only read values.
- **`ImplicitTypeConversionAnalyzer` now reports the conversion that actually disables an index.** It guessed column types from their names and reported numeric columns compared to quoted numbers (`user_id = '42'`) and date columns compared to integers. `EXPLAIN` on MariaDB and PostgreSQL shows the index still used in those cases: the literal is converted once. The comparison that loses the index is the reverse, a text column compared to a number (`code = 123`), which MySQL and MariaDB evaluate by casting every row, while PostgreSQL rejects it. The analyzer now reads column types from the Doctrine metadata and reports only that case; it stays silent without an entity manager or for columns Doctrine does not map. A MySQL platform test runs `EXPLAIN` on each case against a real server.
- **`EntityManagerClearAnalyzer` now warns from 50 writes on a table instead of 20.** Twenty writes in one request, such as an order saved with twenty lines in a single `flush()`, hold twenty entities in the identity map and carry no memory risk, yet were reported as a "Memory Leak Risk" warning. The default follows the value `config/packages/doctrine_doctor_recommended.yaml` already described as realistic for batch processing; `analyzers.entity_manager_clear.batch_size_threshold` still overrides it.
- **PHPStan now checks argument types.** The `argument.type` and `argument.templateType` identifiers were ignored project-wide, which hid the `SqlStructureExtractor` crash fixed above. The remaining findings were imprecise annotations: a stale `@phpstan-return` that overrode the correct `@return` in `QueryCachingOpportunityAnalyzer`, list/array and `class-string` mismatches, and eight suggestion templates that passed an unchecked context value to `basename()`. With those fixed, both identifiers are enforced again.
- **Array access on association and embedded mappings removed ahead of ORM 4.** ORM 4 drops `ArrayAccess` from its mapping objects, but ORM 3 only deprecates it on some of them and not at all on `AssociationMapping`, so `$associationMapping['targetEntity']` works silently today and becomes a fatal error on ORM 4. Thirteen analyzers and helpers now read `AssociationMapping` and `EmbeddedClassMapping` through their properties and `type()`. A custom PHPStan rule, `NoMappingArrayAccessRule`, reports any array access on a Doctrine mapping object so the pattern cannot come back.
- **`MissingTransactionOnBatchAnalyzer`, `NPlusOneSqlAnalyzer`, `TypeHintMismatchAnalyzer` and `MissingTransactionOnBatchIssue` are no longer `final`**, like every other analyzer and issue, so they can be extended or decorated the same way.
- **Analyzers no longer rely on APIs removed in ORM 4 and DBAL 5.** `UniqueEntityWithoutDatabaseIndexAnalyzer`, `StringDefaultExpressionAnalyzer`, `SingleTableInheritanceNullableColumnAnalyzer` and `NullablePrimaryKeyAnalyzer` read field mappings with array access, deprecated since ORM 3.1 (doctrine/orm#11211); they now go through `MappingHelper`. `OrderByNullableLeadingColumnAnalyzer` (`Column::getName()`), `StructuralMissingIndexAnalyzer` (`Index::getColumns()`, `Index::isPrimary()`) and `MissingIndexAnalyzer` (`Connection::quoteIdentifier()`) use the DBAL 4 replacements when available and fall back otherwise. The `isPrimary()` branch was dropped rather than replaced: the leading column of the primary key is already matched as the leading column of an index. Regression tests assert that none of these deprecations fire.

### Removed

- **`AutoGenerateProxyClassesAnalyzer`.** It parsed the production YAML for `doctrine.orm.auto_generate_proxy_classes`, an option DoctrineBundle 3.0 removed. Since this bundle requires DoctrineBundle ^3.0, an application declaring the option no longer boots, so the analyzer could never report anything. `DoctrineCacheAnalyzer` keeps checking the running EntityManager when generated proxies are in use. The `doctrine_doctor.analyzers.auto_generate_proxy_classes` option is still accepted so existing configurations keep booting, but it is deprecated and has no effect.
- **`PaginationSuggestion`**, which nothing used.
- **`FlushInLoopAnalyzerModern`**, a draft variant of `FlushInLoopAnalyzer` that was registered but never tagged, so it never ran. Its real-database scenarios now exercise `FlushInLoopAnalyzer`.

### Fixed

- `WritableEntityOnView` lists views with `listViews()` on DBAL versions that lack `introspectViews()` (DBAL 3.8
  and early 4.x), instead of silently finding no view.
- `CartesianProduct`: the multi-step hydration code uses the entity the query starts from and its associations
  (`FROM App\Entity\Product p LEFT JOIN p.variants`). It used a fixed `User` entity and the joined table names as
  associations (`u.sylius_product_variant`), which is not valid DQL.
- The index suggested for a filtered and sorted query puts the filtered columns first, then the sort column, and keeps
  the column spelling (`createdAt`, not `createdat`). It led with the sort column, which reads the table in that order.
- An inefficient index or an OR across joined tables on a slow query is no longer hidden behind the `Slow Query`
  finding on the same SQL: both are kept, the slow query says that it is slow, the other one what to change.
- French: the `IneffectiveLike` title and description write the duration "12.89 ms" instead of "12.89ms".
- `MigrationState` names what the diff would delete (`table legacy_newsletter, app_wishlist.added_at`) instead of
  quoting the SQL, so that the CLI report, which shortens messages, shows all of it.
- `MigrationState` said "3 of which drop a table or a column" and named only two of them. Every destructive statement
  is now named (up to five).
- A baseline entry now also matches a finding by title and file, so renaming a finding type no longer brings it back
  as new. Several types were labels (`Find All`, `Flush In Loop`, `Lazy Loading`, `Slow Query`, `Configuration`,
  `Missing Transaction on Batch`): they are now identifiers (`find_all`, `flush_in_loop`…), like the others, without
  breaking existing baselines.
- Database configuration findings printed `🪪  Database Config` in the report, a label instead of an identifier like
  every other finding. They now print `🪪  database_configuration`.
- `CascadeAll` warned about `cascade: ['all']` on a OneToMany or OneToOne with `orphanRemoval: true` (a country and
  its provinces). That is the composition Doctrine documents for cascades: removing the owner must remove them. Those
  associations are no longer reported.
- `OrderByNullableLeadingColumn` still reported a nullable sort column when the WHERE clause already excludes NULL
  (`col IS NOT NULL`, `col > ?`, `BETWEEN`, `IN`), which is the fix it suggests.
- `--show-suggestion=ID` printed the whole report before the requested suggestion, and could not find an ID kept in
  the baseline when `--baseline` was given. It now prints the suggestion alone, whatever the baseline.
- `ForeignKeyMapping` missed an id stored as an integer when the field names a role before the entity
  (`defaultProductId`, `mainCustomerId`): it now also matches the entity that ends the field name.
- A foreign key column without the `_id` suffix (`tree_root`, `country_code`) was reported as critical. It is a naming
  convention, nothing breaks: it is now an info.
- `doctrine:doctor:analyze`: a finding without a suggestion printed an empty `💡 --show-suggestion=…` line. It now
  reads `💡 Details: --show-suggestion=…`, and the STI finding has its own suggestion (a CHECK constraint on the
  discriminator).
- `InsecureRandom` findings had no file nor line in the report: they now point to the method.
- `InnoDBEngine` said "1 tables": a single table is now named in the title.
- `JoinOptimization` looked for the NOT NULL foreign key in the joined table: a LEFT JOIN to the inverse side of an
  optional OneToOne (a user and their avatar) was reported as critical, and following the advice drops the rows
  without a match. It now checks the key held by the other table, and leaves alone a join that starts from a table
  itself reached by a LEFT JOIN, where an INNER JOIN would cancel the first one.
- `OrderByWithoutLimit` reported the ORDER BY of fetch-joined collections (`#[OrderBy]` on variants, images…) as a
  sort of the results, and advised removing it or adding a LIMIT, which breaks the collections. A sort that only uses
  joined tables is now left out.
- `NamingConvention` skipped a reserved table name matching its entity (`Order` in `order`) and said that Doctrine
  quotes identifiers. Doctrine quotes them in the schema it creates, but not in the SQL of DQL queries, which fail
  with a syntax error. Reserved names are now warnings, read from the database platform's keyword list (`USER` is
  reserved on PostgreSQL, not on MySQL), and names quoted in the mapping are left out.
- `MissingEmbeddableOpportunity` suggested an `Address` value object to the `Address` entity itself, and reported a
  single field (`$email`) as properties that "together form" a value. It now needs at least two fields of the
  pattern, and skips the entity named after the value.
- `SingleTableInheritanceNullableColumn` reported, as critical, that inserting a sibling fails when a subclass field
  is not nullable. Doctrine's schema tool creates every column of a single-table subclass as nullable, so no insert
  fails. The finding is now an info that says what really happens: the database does not enforce the field, only the
  PHP code does, and a CHECK constraint or Class Table Inheritance keeps the rule in the database.
- `EntityStateConsistency` reported every required ManyToOne or OneToOne without `cascade: ['persist']`, which is
  the normal mapping of an association to an entity that lives on its own (43 warnings on a Sylius shop), and implied
  adding a cascade. It now reads the application code (`analysis.source_dirs`) and reports only a new entity attached
  inline to such an association, `->setCustomer(new Customer())` or `$this->customer = new Customer()`, which cannot
  have been persisted and makes `flush()` fail. The finding gives the file and the line.
- The `DQLInjection` message said "no bound parameter" for queries that bind other values, and quoted the start of
  the SELECT. It now quotes the concatenated comparisons, such as `s1_.name LIKE '%lin%'`.
- `SensitiveDataExposure` said that the serializer includes any sensitive field without `#[Ignore]`. When Symfony's
  serializer is installed, it now reads its mapping (attributes, XML or YAML, parent classes included): a field
  ignored there, or left out of every group while the other fields have groups, is not reported, and a field in
  groups is reported with the groups that serialize it. The message says what is missing instead of asserting a leak.
- `DQLInjection` missed a value concatenated into a Doctrine query when the query also had a bound parameter, or
  when the value was compared with `LIKE`: `locale = :locale AND name LIKE '%" . $terms . "%'` was only reported
  once someone typed an attack. It is now reported on any search. A literal written in a library that built the query
  (a shop framework, for example) counts as a constant of the code, like one written in the application.
- N+1 caused by the inverse side of a OneToOne (loaded with each entity because Doctrine cannot make it lazy) was
  reported as a lazy-loaded collection, and two of them on one entity as a cartesian product risk. It is now titled
  `(inverse OneToOne)`, with the OneToOne suggestion, and no longer counts as a collection. On Doctrine ORM 3, the
  collection behind an N+1 is resolved again from the mapping, so the suggestion names it.
- `ColumnType` suggested native enums for open lists (currency, country, language and locale codes, MIME types,
  fields ending in `Code`) and for columns holding a single value, and reported the same field again for each mapped
  superclass of the hierarchy. On a Sylius shop, enum suggestions went from 38 to 8, all distinct (#106).
- `DQLInjection` reported a constant of the code, such as `->where("o.state = 'completed'")`, as a DQL built by
  string concatenation. A literal that is written as is in the application file that ran the query is no longer
  reported; a literal that comes from elsewhere still is.
- `ManyToManyWithExtraColumns` findings name the entity and the field (`Join Table With Extra Columns:
  Customer::$wishlist`), so the report shows their file and line. They were listed without a location.
- `SQLInjectionInRawQueries` (static half) also reads the application code (`analysis.source_dirs`), knows the DBAL
  `fetch*()` and `iterate*()` methods, and sees SQL concatenated straight in the call
  (`$connection->fetchAllAssociative("… '" . $action . "'")`). Its findings name the class and method, so the report
  shows their file and line.
- A LIKE with a leading wildcard is no longer merged into a "function wraps the predicate column" finding on the same
  query: both causes are reported.
- `DivisionByZero` reads `COUNT(...)` and `SUM(...)` divisors whole, and reports them only when the dividend is not an
  aggregate (`SUM(x) / COUNT(*)` is NULL, not an error, when no row matches).
- `CascadeRemoveOnIndependentEntity` named every relation "ManyToMany"; it now names OneToMany and OneToOne relations
  as such.
- Per-entity grouping of findings (type mismatches, float for money, uninitialized collections…) took the entity
  from a word of the description when the issue did not name it: "on every flush" grouped every
  `PropertyTypeMismatch` finding under "every", so only one was reported and which one depended on the metadata load
  order. The class named in the issue data, then in the title, is used first. `PropertyTypeMismatch` now names the
  entity and the field, and its titles no longer contain a literal `\$`. Projects will see the findings that were
  hidden: regenerate the baseline.
- `NullComparison` also reports `col = ?` when the bound parameter is NULL, as Doctrine produces for
  `->andWhere('s.shippedAt = :value')->setParameter('value', null)`. Only `= NULL` written in the SQL was seen.
- Aggregates next to a join are judged one by one. `SUM(o.total)` with orders joined to their customer is no longer
  reported (each order appears once), and `SUM(o.total)` next to a `COUNT(DISTINCT o.id)` is reported when a join with
  the order lines repeats the orders: a DISTINCT elsewhere in the SELECT no longer marks the whole query as safe. The
  message names the aggregate, its table and the table that repeats its rows.
- `SetMaxResultsWithCollectionJoin` stayed silent on the most common case: a translation joined on `locale` (or any
  join with an extra `AND x.y = ?`) silenced the warning for every other join of the query. Each fetch-joined table
  is now checked on its own; a filtered join counts as one row only when its columns cover the primary key or a
  unique constraint of a mapped table. A grouped query (`GROUP BY`) is no longer reported: its LIMIT counts groups.
- A LIMIT on a fetch-joined collection is no longer merged into a performance finding on the same query: it returns
  wrong results and is always reported on its own.
- `EntityManagerInService` said a class "only uses" the EntityManager to reach repositories even when it also built
  queries with it. The message now lists the methods actually called on the EntityManager.
- A finding that gives an explicit file and line (such as `CollectionFilteredInPhp`) could be located at the start of
  the class named in its title instead, depending on the classes PHP had already loaded. The explicit line now wins.
- Mapping findings that share a title and a field name (for example `adjustments` on `Order`, `OrderItem`
  and `Shipment`) were merged into one, and the one kept depended on the metadata load order. The same
  project could report different findings locally and in CI, which broke baselines. They are now kept apart.
- **The pending-analysis listener no longer builds services before authentication.** `kernel.request` listeners are instantiated before the firewall runs, and `PendingAnalysisSubscriber` (2.12.0) pulled in the profiler, every data collector and Twig with its globals. An application Twig global reading the user in its constructor then saw `null` and failed (`Call to a member function getOrganisation() on null`). The subscriber now receives its analyzer as a service closure, built only for `_wdt` and `_profiler` requests.
- **Each analyzer no longer parses the same SQL again.** About forty call sites ran `new Parser($sql)` on every query, so a request with 149 queries spent 15.8 s in the runtime analysis. A shared, bounded `SqlParserCache` parses each distinct statement once: 0.48 s on the same queries, with identical findings.
- **The static SQL caches are bounded.** `SqlNormalizationCache` and `CachedSqlStructureExtractor` grew for the lifetime of the process, which leaks in worker runtimes. Each cache now keeps at most 2,000 entries (FIFO).
- **The Flex recipe no longer breaks `prod`.** It registers the bundle in `dev` and `test` only, but copied its configuration to `config/packages/`, loaded in every environment: `There is no extension able to load the configuration for "doctrine_doctor"`. The configuration now sits under `when@dev` / `when@test`, and the in-repository recipe file, which used options the bundle no longer accepts, is valid again; a test checks both.
- **`TimestampableTraitAnalyzerTest` no longer depends on test order.** It picked issues whose title contained "mutable" or "nullable", which also matched setter issues on fixture entities loaded by other tests.
- **`onDelete="CASCADE"` without `cascade="remove"` was reported with a false claim.** `OnDeleteCascadeMismatchAnalyzer` and `BidirectionalConsistencyAnalyzer` both reported it, saying `$em->remove()` leaves the children in place. It does not: the ORM issues a `DELETE` for the parent and the database cascades, leaving no child row on MySQL or PostgreSQL. The only difference is that the children's `preRemove`/`postRemove` callbacks and entity listeners do not run. `OnDeleteCascadeMismatchAnalyzer` now reports the case only when the children have such hooks, and names them; `BidirectionalConsistencyAnalyzer` no longer reports it, which removes the duplicate and its template.
- **`ImplicitTypeConversionAnalyzer` reported integer-bound parameters on PostgreSQL, where they are harmless.** `pdo_pgsql` prepares statements natively, so PostgreSQL types a parameter from the column it is compared to: `EXPLAIN` shows an index scan for an integer-bound parameter on an indexed `VARCHAR`, and the claim that PostgreSQL rejects the comparison only holds for a literal. The integer-parameter case is now reported on MySQL and MariaDB only; the literal case, an error on PostgreSQL, is still reported everywhere. Platform tests cover both servers.
- **Pagination checks no longer mistake SQL text for ordering.** `ORDER BY` inside a literal, comment or unrelated subquery does not suppress the warning. The Doctrine paginator exception now checks the actual ordering of its `dctrn_result` derived table, and the single-row exception reads the outer query's limit.
- **PostgreSQL index candidates must match a bare-column comparison.** A column name appearing in a string value or inside a function or cast no longer makes its ordinary index suppress a missing-index warning. Partial indexes and filters containing alternative `OR` branches are not inferred to be usable from the column name alone.

- **The second-level cache opportunity stayed next to the N+1 it duplicates.** With bound parameters recorded, as the Symfony profiler does, a lazy-loading loop also raised `Doctrine 2LC Opportunity (10 fast entity loads)`, which the deduplicator did not merge into the N+1: its title pattern missed "10 fast entity loads", its entity pattern read `loads` from "entity loads" because `/i` made `[A-Z]` match lowercase, and a description mentioning "benefit from Doctrine" was read as table `Doctrine` before the SQL. The title pattern now accepts up to two words before the unit and `loads`, the entity pattern only matches capitalised names, and the SQL `FROM` table is read before description prose. The integration test query logger now records bound parameters and types like Symfony's profiler, so integration tests see what production sees; that is how this surfaced.
- **`DQLInjectionAnalyzer` reported one DQL literal twice.** A query such as `WHERE u.email = 'user1@example.com'` matched both the unparameterized-literal check and the generic pattern scan, which produced `DQL Injection Risk: ... concatenated literal value` and `Security Warning: 1 queries with potential injection risks` for the same statement. Each query now yields one issue: the critical pattern issue when the SQL shows a tautology or similar, otherwise the unparameterized-literal one. Integration tests cover both through real DQL.
- **`NPlusOneAnalyzer` reported the same query repeated as an N+1.** Five identical `SELECT COUNT(...)` calls were reported as `N+1 Query Detected (unknown)` with fetch-join advice, though nothing varies between runs and no join can help. The repeated query analyzers already cover that case with caching advice. A group whose statements are identical, without placeholders or with the same bound parameters, is now left to them; a group with placeholders but no recorded parameters is still reported.
- **`TransactionBoundaryAnalyzer` reported the recommended `wrapInTransaction()` pattern as a critical nested transaction.** DBAL 4 nests transactions with savepoints, so a `flush()` inside `wrapInTransaction()` runs `SAVEPOINT DOCTRINE_2`, which MySQL, MariaDB and PostgreSQL honour. The analyzer counted the savepoint as a nested transaction and claimed inner transactions are ignored. Savepoints now only track nesting; the issue is raised for a second `START TRANSACTION` on an open transaction, and its description now says what actually happens: MySQL and MariaDB commit the open transaction implicitly. Savepoints also broke the other checks: each flush in an explicit transaction opened its own savepoint, so `Multiple Flush in Transaction` counted one flush per savepoint and never fired on DBAL 4, and each savepoint reset the transaction start time used by the long-transaction check. Savepoints now share the flush count and start time of their enclosing transaction. Two existing integration tests, skipped because "SQLite emits SAVEPOINT" (DBAL 4 does on every platform), run again, and a new one covers `wrapInTransaction()` with a real flush.
- **`PaginationWithoutOrderByAnalyzer` asked for an ORDER BY that Doctrine's Paginator had already applied.** The Paginator moves the DQL `ORDER BY` into a derived table and puts the `LIMIT` on the outer query, so a correctly ordered paginated query was reported as non-deterministic, with advice to add the clause it already had. An `ORDER BY` in a subquery now counts; a Paginator query without any `ORDER BY` is still reported. An integration test runs both through the real Paginator.
- **One N+1 loop was reported up to three times.** `IssueDeduplicator` merges the issues several analyzers raise for one repeated query by table and count, but it read the table from issue text with patterns lacking word boundaries: "execution time" yielded the table `time`, "Collection N+1" the table `n`, "Pagination Without" the table `without`. On Doctrine's SQL, a lazy to-one loop therefore kept `N+1 Query Detected`, `Lazy Loading in Loop` and `Lazy Loading Detected`, and a lazy collection loop kept `N+1 Query Detected` and `Frequent Query Executed`. Each loop now yields the single N+1 issue, with the others attached as duplicates. An integration test runs the real analyzers on both loops.
- **`NPlusOneSqlAnalyzer` reported ORM lazy loading as an N+1 loop "in DBAL code".** It grouped every repeated `SELECT`, so the classic lazy-loading loop produced two issues: `NPlusOneAnalyzer`'s, and this one, which blamed DBAL code and suggested hand-written SQL where a fetch join is the fix. Both survived deduplication. Queries Doctrine generated, recognised by its `<column>_<n>` column aliases or a `Doctrine\ORM` backtrace frame, are now left to `NPlusOneAnalyzer`. For real DBAL loops the suggestion now shows the repeated query rewritten with `IN (?)` and an `ArrayParameterType` parameter.
- **SQL injection suggestions showed code from the wrong layer or an API DBAL 4 rejects.** The template used by `QueryBuilderBestPracticesAnalyzer`, which detects concatenation in an ORM QueryBuilder, showed raw DBAL code and fixed it with `bindValue(1, $id, \PDO::PARAM_INT)`, which DBAL 4 rejects because it expects a `ParameterType`. The fix now matches the layer: `setParameter()` for a QueryBuilder, and `executeQuery()` with `ParameterType` for raw SQL. The raw-query suggestion also no longer calls an `(int)` cast unsafe.
- **`MissingIndexAnalyzer` reported missing indexes on PostgreSQL for plans that used one.** Its PostgreSQL plan reader never filled `key` or `possible_keys`, so an `Index Scan` or bitmap scan estimating at least 1000 rows, or a `Seq Scan` PostgreSQL chose over an existing index for low selectivity, was reported with a `CREATE INDEX` suggestion. Plan nodes now carry the index they use (a bitmap heap scan takes it from its bitmap index scan child), and a sequential scan whose `Filter` starts an existing index lists that index as a candidate, like MySQL's `possible_keys`. A PostgreSQL platform test runs both cases, plus a filter on an unindexed column that is still reported, against a real server.
- **`MissingIndexAnalyzer` suggested creating indexes that already existed.** It reported "Missing Index Detected" with a `CREATE INDEX` suggestion whenever `EXPLAIN` estimated at least 1000 rows, even when the plan used an index (`ref`, `range`, full index scan) or listed one in `possible_keys` that the optimizer skipped for low selectivity. On MariaDB, a year-wide range on an indexed `created_at` column was reported this way. A missing index is now reported only when `EXPLAIN` shows no candidate index at all; a MySQL platform test runs both cases against a real server.
- **`NestedRelationshipN1Analyzer` missed the nested N+1 a loop actually produces.** It required each level's queries to form a contiguous block, but a `foreach` calling `$comment->getPost()->getAuthor()` makes Doctrine load the levels in turn: post, author, next post, next author. On real Doctrine SQL the analyzer therefore never reported the classic case. A non-contiguous group now counts when it loads rows by primary key (lazy to-one proxies) and only alternates with other such groups, with no unrelated `SELECT` in between; alternating loads by foreign key, which are per-row collection loads, stay excluded. A new integration test runs the loop on a real `EntityManager` and failed before this fix.
- **`FindAllAnalyzer` reported filtered queries as unrestricted.** It inferred the presence of a `WHERE` clause from the bare columns found in it, so a query filtering only on a function of a column, such as the case-insensitive lookup `WHERE LOWER(email) = ?`, was reported as selecting a whole table. It now asks the SQL parser whether the statement has a `WHERE` clause at all.
- **`SqlStructureExtractor` crashed with a custom join extractor.** When given a `JoinExtractorInterface` other than `SqlJoinExtractor`, it built its default pattern detector with `null`, which the detector's constructor rejects with a `TypeError`. It now falls back to a default `SqlJoinExtractor` for the detector. Found by re-enabling PHPStan's `argument.type` check.
- **Required to-one associations were never detected.** `EntityStateConsistencyAnalyzer` (required association without cascade persist) and `PropertyTypeMismatchAnalyzer` (nullable property on a `NOT NULL` join column) read the join column as an array, but on ORM 3 it is a `JoinColumnMapping` object, so every association was treated as nullable and neither check could ever fire. They now use `MappingHelper::isJoinColumnNullable()`, and fixtures cover both detections.
- **`CascadeAllAnalyzer` under-rated `cascade="all"` on ManyToMany and OneToOne associations.** It guessed the association type from the mapping class name, looking for `ManyToManyAssociation` and `OneToOneAssociation`, but ORM 3 instantiates `ManyToManyOwningSideMapping`, `OneToOneOwningSideMapping` and their inverse-side counterparts. Such associations were reported as `Unknown`, so a ManyToMany cascading everything to an independent entity came out as a warning instead of critical. The test covering it accepted either severity, which hid the problem; it now asserts critical. The same class-name guessing was duplicated in eight analyzers and helpers; they now share `MappingHelper::getAssociationType()`, which reads `AssociationMapping::type()`.
- **`FlushInLoopAnalyzer` missed flush-in-loop in real applications.** It only recognised a flush when a write was immediately followed by a `SELECT`. But `flush()` wraps its writes in a transaction, and Symfony's Doctrine debug middleware logs `"START TRANSACTION"` and `"COMMIT"` as queries, so in a profiled request the write is followed by `COMMIT` and the pattern never matched; the canonical `persist()` + `flush()` loop, with no read in between, was not recognised either. A `COMMIT` closing at least one write now ends a flush. The only test running the analyzer against a real database targeted the unused draft variant; it now covers the active analyzer, and failed before this fix.
- **Cascade findings were reported twice.** The "unified" `CascadeAnalyzer` re-implemented the rules of `CascadeAllAnalyzer`, `CascadeRemoveOnIndependentEntityAnalyzer` and `CascadePersistOnIndependentEntityAnalyzer` with the same titles, and the `Integrity/*` glob tagged it alongside them, so every `cascade="all"`, `cascade="remove"` or `cascade="persist"` finding ran twice. It covered no case the dedicated analyzers miss and had no tests, so it is removed.
- **The deduplicator hid findings on other fields of the same entity.** Metadata analyzers reuse one title for every field they flag, and the fallback signature was built from the title and the entity only, so two `cascade="all"` associations on the same entity collapsed into one issue and the second field disappeared from the profiler. The signature now includes the issue's `field` when it carries one.
- **`DoctrineCacheAnalyzer` reported proxy auto-generation that Doctrine ignores.** With native lazy objects (ORM 3.4+ on PHP 8.4, always on since DoctrineBundle 3.1) Doctrine no longer generates proxy classes, so `auto_generate_proxy_classes` has no effect, and `Configuration::getAutoGenerateProxyClasses()` is deprecated (doctrine/orm#12005). The runtime check now skips when native lazy objects are enabled, instead of raising a critical finding and a deprecation on every profiled request.
- **The partial object advice could turn a full load into an N+1.** `PartialObjectAnalyzer` recommended `SELECT PARTIAL` first and described the result as read-only. With native lazy objects, reading a field left out of the `PARTIAL` list loads it on access, one query per entity, and partial objects stay managed rather than read-only. The suggestion now leads with DTO (`SELECT NEW`), array and scalar hydration, keeps partial objects last, and states the lazy-loading cost; the `excessive_hydration` template carries the same warning.
- **Pagination advice pointed to a deprecated class.** ORM 3.7 deprecates `Doctrine\ORM\Tools\Pagination\Paginator` in favour of `OffsetPaginator`, and adds a `CursorPaginator` for keyset pagination. When they are installed, `SetMaxResultsWithCollectionJoinAnalyzer` now recommends `OffsetPaginator` with a `Window`, and `DeepOffsetPaginationAnalyzer` points to `CursorPaginator`; older ORM versions keep the previous advice.
- **Queries issued by the ORM 3.7 paginators were not recognised as paginator queries.** `PaginatorQueryDetector` only matched `Pagination\Paginator`, so `JoinOptimizationAnalyzer` and `UnusedEagerLoadAnalyzer` would report the internal queries of `OffsetPaginator` and `CursorPaginator` as if the application had written them. Any class of the `Doctrine\ORM\Tools\Pagination` namespace now counts.

## [2.10.3] - 2026-09-09

### Added

- **Three new Integrity analyzers for mappings Doctrine accepts but ORM 4 will reject.** They cover mappings that Doctrine itself does not reject, drawn from the ORM 3.6 and DBAL 4.4 deprecation cycle. `DiscriminatorColumnAnalyzer` reports a discriminator column whose length cannot hold the longest key of its own `DiscriminatorMap` — the value is truncated on write and the row can no longer be resolved back to its class — and, separately, a Single Table Inheritance hierarchy with no index on the discriminator column, where every subclass query appends a filter on it and scans the whole table. `NullablePrimaryKeyAnalyzer` reports primary key columns mapped as `nullable`, deprecated in ORM 3.6 (doctrine/orm#12126) and rejected in 4.0. `StringDefaultExpressionAnalyzer` reports raw SQL string defaults on temporal columns, deprecated in ORM 3.6 (doctrine/orm#12252) in favour of the `DefaultExpression` value objects added in DBAL 4.4 (doctrine/dbal#7195); it mirrors `SchemaTool` exactly, matching only temporal types whose default equals the current platform's own current-date/time SQL, so a string column holding the same literal is left alone.
- **A fourth check was considered and deliberately left out.** Detection of an entity missing from its root's `DiscriminatorMap` cannot work: `ClassMetadataFactory` throws `mappedClassNotPartOfDiscriminatorMap` on that mapping, so `getAllMetadata()` never returns and no analyzer can observe it. Abstract classes escape the throw but legitimately carry no discriminator value. The same applies to invalid enum entries, which `invalidEntriesInDiscriminatorMap` already rejects.
- **The three analyzers are not gated by ORM version.** `doctrine/doctrine-bundle` 3.x requires DBAL `^4.0`, which floors the ORM at 3.x, so an ORM 2.20 user cannot install this bundle and a version guard would be unreachable code.
- **Rector now runs in CI.** Rector was in `composer check` but in none of the workflow jobs, which is how 106 files accumulated without a single red build. The gate is now enforced where it is visible.

### Changed

- **The three query field accessors every SQL-inspecting analyzer needs are now a shared trait.** `extractSQL()`, `extractBacktrace()` and `extractExecutionTime()` were copied into each one, byte-identical in all but one file, and are now a single `QueryFieldAccessorTrait` under `src/Analyzer/Concern/`. 13 analyzers drop 224 lines net. The accessors exist because a collected query reaches an analyzer either as a `QueryData` object or as the legacy array shape, so each one has to handle both. `QueryCachingOpportunityAnalyzer` held a variant written with `if`/`return` instead of a ternary, and one without a `?? ''` fallback on an already-typed property; both are equivalent and were folded into the shared version. The public `AnalyzerInterface` is untouched — passing a prepared context object to `analyze()` would have been the deeper fix, but that contract is documented for third-party analyzers and changing it would break them.
- **Four redundant top-level directories are folded away.** This takes the tree from 20 to 16 and the Deptrac layer list from 18 to 15. `Helper/` held a single class while `Analyzer/Helper/` held nine, so `MappingHelper` moves there and the redundant layer disappears; `Cache/SqlNormalizationCache` moves under `Infrastructure/Cache/`, where an infrastructure-level static cache belongs. Both had their namespaces and 39 imports updated, and the `StaticAccess` exception list in `phpmd.xml` was pointing at the old fully-qualified names, which is what caught the move. `Utils/` (68 references) and `Metadata/` are deliberately left alone: renaming them costs more than the tidiness is worth, and `Metadata/` carries the EntityManager decorator, a real boundary. Deptrac stays at 0 violations with no baseline, and the uncovered count drops from 1810 to 1805 — exactly the five deleted classes.
- **`doctrine/orm` in `require-dev` is pinned to `^3.0`, no longer resolving the unreleased 4.x branch.** No 4.x has been released — Packagist lists only the `4.0.x-dev` branch — so the upper bound allowed the development branch of an unreleased major to be resolved, whose BC breaks are by definition unknown and untested here. ORM 3.6 already deprecates mappings that 4.0 will reject, which is exactly the window in which an accidental resolution would fail in confusing ways. The constraint was widened in ec60e80 as part of a broad modernization commit rather than as a deliberate targeting of ORM 4, and nothing in the CI matrix, the documentation or the code refers to it. Runtime dependencies are unaffected: the bundle requires `doctrine/doctrine-bundle` rather than the ORM directly, so this changes only what the bundle's own test suite resolves against.
- **Rector's PHP 8.4 modernization is applied across 106 files.** `composer check` was red on `main` even on an untouched checkout, because Rector reported those files while none of the CI jobs ran it — so the combined gate had drifted out of reach locally without anything failing publicly. By volume the rules were `NullToStrictStringFuncCallArgRector` (43 files), `AddOverrideAttributeToOverriddenMethodsRector` (26), `NewMethodCallWithoutParenthesesRector` (12), `StringClassNameToClassConstantRector` (10), and fourteen others with five or fewer occurrences. Two needed correcting afterwards: `NewInInitializerRector` promoted four lazily-initialized dependencies into constructor defaults but kept the parameter nullable, turning four non-nullable properties into nullable ones — PHPStan caught it as six `cannot call method on X|null` errors, and the nullable markers were removed since the default is always an instance; ECS then reformatted the constructors Rector had collapsed onto single lines. The suggestion templates were validated separately, since that directory is excluded from ECS, PHPStan, Deptrac and PHPMD and is policed only by `bin/validate-suggestion-templates.php` — all 112 pass, which matters because `NullToStrictStringFuncCallArgRector` inserts casts of exactly the shape that validator rejects when they are not a known escaper. Deprecation notices in the test suite dropped from 10 to 8.

### Fixed

- **The analyzer catalog documented 58 of the 98 registered analyzers, with stale category totals.** It announced 19 Performance, 4 Security and 35 Integrity against a reality of 30, 6 and 53, with Configuration carrying no total at all. All 37 missing analyzers are now listed, the totals match the code, and Configuration gained an overview section. Three trait analyzers (`Timestampable`, `Blameable`, `SoftDeleteable`) were described under Configuration although they live in `Integrity/`, and `GetReferenceAnalyzer` was listed under Integrity although it lives in `Performance/` — both are now filed under the category they actually belong to. Descriptions were read from each analyzer's source rather than scraped, since two of them carry no docblock and the titles are built with `sprintf()`. Two classes stay out of the catalog on purpose and the page now says why: `MissingIndexAnalyzerConfig` is a configuration object, and `FlushInLoopAnalyzerModern` is excluded from the `doctrine_doctor.analyzer` tag, so it never runs. Also fixes two duplicate section numbers (`3.2`, `5.2.2`) that predate this change.
- **Two analyzers reporting different problems on the same table no longer swallow each other.** `IssueDeduplicator::getTableRelatedSignature()` had grouped issues on the text of their title: any issue whose title contained `Index` was filed under `table_performance:{table}`, and `ORDER BY` or `findAll` under `table_query:{table}`. Two analyzers reporting genuinely different problems on the same table were merged whenever both titles happened to mention an index, and the second one vanished from the panel — reproduced with `missing_index` and `unique_entity_without_index` on a `users` table. The method now keys on `IssueType` (`MISSING_INDEX`, `FIND_ALL`), with the title match kept only for issues carrying a type that is not a recognised `IssueType` value, since some are still created with a literal string rather than the enum. Three characterisation tests cover the collision, the proxy pair that must stay separate, and the same-type case that must still merge.
- **The runtime proxy auto-generation finding no longer disappears behind the config-file one.** The two analyzers reported proxy auto-generation under the identical title `Proxy Auto-Generation Enabled in Production`, at critical severity. Identical titles gave them the same deduplication signature, so `IssueDeduplicator` collapsed them into one and filed the runtime finding under `getDuplicatedIssues()`, where the panel never shows it — the config-file diagnosis was displayed and the independent runtime confirmation silently disappeared. The titles now name their source — `(config file)` and `(runtime)` — and the runtime message states that the value comes from the EntityManager and therefore includes overrides applied after the configuration files are loaded. Detection is unchanged: the two were kept separate rather than merged because they read different sources and neither covers the other. `AutoGenerateProxyClassesAnalyzer` parses the production YAML and has no environment guard, so it warns from the dev profiler before anything is deployed; `DoctrineCacheAnalyzer` reads `getAutoGenerateProxyClasses()` behind a `prod` guard and is the only one that sees a runtime override the YAML does not show. Each of the two divergent cases is detected by exactly one of them, verified across the full matrix of config value, runtime value and environment.

- **Development files are no longer shipped inside the Composer package.** A `.gitattributes` now marks the CI workflows, the quality tooling configuration, `docs/` and `tests/` as `export-ignore`, so `composer require` no longer pulls them into `vendor/`. `.castor.stub.php` is deleted outright: it carries a `You can safely ignore this file in your VCS` notice, and IDEs were loading it from `vendor/` in consuming projects and reporting its class definitions as duplicates. Reported and fixed by @thePanz in #137.

### Removed

- **`src/Detector/` and `src/Generator/` are deleted, 202 lines never wired to anything.** `DetectorInterface` / `PatternDetector` were never imported anywhere in the repository's entire git history, and the detectors actually in use live in `src/Analyzer/Helper/` and `src/Analyzer/Parser/`. `MigrationGenerator` and `RepositoryCodeGenerator` had no PHP usage either: their only two references were service registrations in `config/services.yaml`, and since `_defaults` sets `public: false`, Symfony strips them at compile time — they were unreachable from the container and undocumented, so no consumer could depend on them. Both directories date from 2025-11-10 and were only ever touched by repo-wide refactors.

## [2.10.2] - 2026-08-24

### Fixed

- Suggestion banners ignored the severity the analyzer reported. `SuggestionMetadata` carries the `Severity`, but `render()` only ever receives the context array, so every template hardcoded its own `alert-danger` / `alert-warning` / `alert-info` class. `FlushInLoopAnalyzer` shows the cost most clearly: it picks critical, warning or info from the flush count, while the template always drew the critical red banner, so three flushes in a loop looked exactly as severe as sixty. `SuggestionFactory` now seeds the context with the metadata severity, leaving an explicit value untouched, and a `severityAlertClass()` helper maps it to the alert class. Applied to the twelve templates whose banner contradicted the severity they were rendered with.
- Templates did not degrade when a context key was missing, though that is a documented requirement. 21 destructured the context array directly: `Performance/index` raised a `TypeError` as soon as any key was absent, and others rendered placeholder text such as `Rename table from '' to ''`. Every context read now has an explicit default and a cast, and `Integrity/code_suggestion` no longer returns an empty description.
- Values routed through a string function skipped escaping. Bare variables went through the template's `$e()`, but `ucfirst($fieldName)`, `strtolower()` and `substr()` were echoed raw in 20 templates — 88 occurrences. These values come from Doctrine metadata rather than request input, so this was not exploitable, but the escaping was structurally absent rather than deliberately skipped.
- Three license headers had been mangled into `<ul><li>` markup by a markdown conversion, 46 templates carried emoji in the profiler output, and 54 opened documentation links with `target="_blank"` and no `rel`.

### Changed

- The shared suggestion chrome — header block, severity banner, code sample and documentation link — was rewritten by hand in every template, so the markup drifted and each fix had to be repeated a hundred times. Four helpers in `src/Template/helpers.php` now own it, and the `naming_convention` cluster is rewritten on top of them as the worked example, from 165 lines to 53. Visible text is escaped with `ENT_NOQUOTES` so apostrophes stay readable in the panel, while attributes keep full quote escaping. Rendered output of all 113 templates was snapshotted before the change and compared after: no drift in rendered text or descriptions, and no CSS class or HTML tag lost.
- `src/Template/Suggestions/` is no longer excluded from ECS and PHPStan. The exclusion was documented as covering "template files with PHP interpolation", but the templates pass both, level 8 included. Two test classes and five validator checks now guard the directory: every template renders with an empty context without raising, the banner follows the severity at all three levels, the layout helpers escape markup, and the validator rejects emoji, missing `rel` attributes, context destructuring without defaults, and echoing the result of a function that is not a known escaper.

### Removed

- `EXAMPLE_SECURE_TEMPLATE` shipped as documentation for the `SafeContext` auto-escaping API but was never referenced by any analyzer, factory or test, while still being picked up as a renderable template. `docs/advanced/template-security.md` covers the same ground, including the same example.

## [2.10.1] - 2026-08-19

### Changed

- The `setMaxResults() with Collection Join` alert now carries the facts of the query that triggered it instead of a fixed block of theory: the LIMIT value and the number of fetch-joined tables, the row count when the profiler reports one, and an explicit note when a result set reached its LIMIT and was therefore very likely truncated in the middle of a root entity. When the query is offset past the first page, the alert also warns that a batch loop bounded by a root entity count can exit early and never read the remaining entities — whole entities lost, not just collection items. Both remediations are given, paginating on identifiers and `Paginator`, with the trade-off between them. Every enrichment degrades to the base message when no row count is available, so the alert stays complete either way. Detection logic is unchanged.

### Fixed

- CI could not install dependencies on any branch. `composer.lock` is not tracked, so every run resolves afresh, and CVE-2026-53965 (reported 2026-08-14) covers `mcp/sdk` `>=0.5.0,<0.7.1`. `symfony/ai-symfony-mate-extension` was pinned to `^0.10`, whose `ai-mate` v0.10 requires `mcp/sdk ^0.6` exclusively, leaving no resolvable set. The constraint now allows `^0.11|^0.12`, which accept `mcp/sdk ^0.6|^0.7` and reach the patched v0.7.1.
- Five pre-existing single-letter closure parameters started failing the PHPMD job: `phpmd/phpmd` is required as `3.x-dev`, and PHPMD 3 applies `ShortVariable` to closure parameters where 2.15 did not. Renamed rather than widening the ruleset exceptions.
- A duplicate `case 'not_snake_case'` in the naming convention test's severity switch was unreachable dead code, reported by newer PHPStan as `switch.duplicateCase`. Removed; behaviour is unchanged.
- `hasOffset()` reported an offset for every `LIMIT` query. The SQL parser exposes an offset of `0` for a bare `LIMIT`, and the guard tested it with `'' !== (string) $offset`, which holds for `"0"`; the standalone-`OFFSET` regex fallback matched `OFFSET 0` for the same reason. It now compares against `0` and ignores a zero offset, so it answers whether the query is actually past the first page. `PaginationWithoutOrderByAnalyzer` derives its severity from this call, so a plain `LIMIT` without `ORDER BY` was reported as `LIMIT/OFFSET pagination` at `warning` instead of `LIMIT` at `info`; both cases are now reported correctly. `OrderByWithoutLimitAnalyzer` is unaffected. The method had no test coverage; a case per pagination form was added, including MySQL comma syntax and explicit zero offsets.

## [2.10.0] - 2026-07-30

### Added

- JSON report export from the profiler panel: an `Export JSON` button on the Doctrine Doctor panel heading downloads the current report (issues, stats, and grouped query timings) as a `.json` file. The payload is rendered into the panel and saved client-side via a `Blob`, so the feature needs no route and no routing configuration in the host application. Query entries are whitelisted field by field to drop the non-serializable `firstQuery` payload (backtrace, connection). Contributed by [@makomweb](https://github.com/makomweb) in [#120](https://github.com/ahmed-bhs/doctrine-doctor/pull/120).

### Security

- The inlined export payload is encoded with `JSON_HEX_TAG`, escaping `<` and `>`. Without it, a captured SQL string containing `</script>` could close the panel's `<script>` block early, and the `<!--<script` sequence could flip the HTML parser into double-escaped state where a later `</script>` no longer closes the element — both turning collected queries into executable markup in the profiler page.

## [2.9.4] - 2026-06-23

### Added

- `OrderByNullableLeadingColumnAnalyzer` (Performance/Integrity): flags `ORDER BY` on a nullable leading column combined with `LIMIT`. `NULL` placement (first or last) is platform- and configuration-dependent, so a query like `ORDER BY requested_at LIMIT 1` can silently skip rows whose sort column is `NULL` depending on the database engine. Info severity, flag-only, never auto-fixed since NULL-first/last is sometimes intentional. Configurable via `doctrine_doctor.analyzers.order_by_nullable_leading_column.enabled`.

### Fixed

- `FlushInLoopAnalyzer` / `FlushInLoopAnalyzerModern`: both were tagged `doctrine_doctor.analyzer` via the same glob registration, producing duplicate/conflicting findings for the same flush-in-loop pattern. `FlushInLoopAnalyzerModern` is now excluded from the tag glob while staying registered and autowireable.
- `GetReferenceAnalyzer`: no longer flags Doctrine's own optimistic-lock version-check re-reads (`SELECT version FROM table WHERE id = ?`) or PHP 8.4 native lazy-ghost object initialization as `find()`-instead-of-`getReference()` candidates. Added `ProxyFactory::createLazyInitializer` / `EntityPersister::loadById` to the lazy-loading backtrace markers alongside the legacy `Proxy::__load` / `__CG__::` ones.
- `DoctrineDoctorDataCollector`: expensive `runAnalysis()` work now runs in `lateCollect()` (after the HTTP response is sent) instead of `collect()` (before), on runtimes where this is safe. Auto-detected via `function_exists('fastcgi_finish_request')` so it works correctly on both php-fpm and persistent/worker-mode runtimes (FrankenPHP/RoadRunner/Swoole). No config flag needed.
- `CollectionJoinDetector::isForeignKeyInJoinedTable()`: compared SQL column names against `getIdentifierFieldNames()` (PHP field paths) instead of `getIdentifierColumnNames()` (actual DB column names). Broke for entities with embedded value-object identifiers, causing `ManyToOne` joins to fall through to an overly-broad table-wide fallback and get misclassified as collection joins.
- `UnusedEagerLoadAnalyzer`: carried its own copy of the now-fixed `CollectionJoinDetector` join-classification logic instead of reusing the shared helper, so it suffered the same value-object-identifier misclassification independently. Deduplicated to delegate to `CollectionJoinDetector`.

## [2.9.0] - 2026-05-23

### Added

- `DeepOffsetPaginationAnalyzer` (Performance): detects deep `OFFSET` pagination in executed SQL — `OFFSET >= 1000` is flagged as a warning, `OFFSET >= 10000` as critical. Cost grows linearly with page depth because the database must read and discard every skipped row. Suggests keyset (seek) pagination via `WHERE id > :lastId ORDER BY id LIMIT N` or an application-level cap on the maximum offset. Handles both `LIMIT n OFFSET m` and MySQL `LIMIT m, n` forms. Thresholds are configurable via `doctrine_doctor.analyzers.deep_offset_pagination.offset_warning_threshold` and `offset_critical_threshold`.
- `PaginationWithoutOrderByAnalyzer` (Performance): detects `LIMIT`/`OFFSET` pagination without an `ORDER BY` clause. SQL does not guarantee row order without an explicit `ORDER BY`, so identical executions can return different rows and consecutive pages can return duplicates or skip rows. Suggests adding a deterministic ORDER BY on a stable, indexed column (typically the primary key) and a PK tiebreaker when sorting by a non-unique column. Skips `LIMIT 1` single-row fetches where ordering is irrelevant.
- `FunctionOnPredicateColumnAnalyzer` (Performance): detects non-sargable functions wrapping a column in WHERE (`LOWER`, `UPPER`, `COALESCE`, `IFNULL`, `ISNULL`, `NULLIF`, `CAST`, `CONVERT`, `TRIM`, `LTRIM`, `RTRIM`, `SUBSTRING`, `SUBSTR`, `CONCAT`, `ABS`, `ROUND`, `FLOOR`, `CEIL`, `CEILING`). Wrapping a filtered column in a function defeats any standard index on that column and forces a full scan with per-row evaluation. Suggests rewriting the predicate so the column appears bare on one side, normalizing values at write time, or creating a functional/expression index. Date functions remain handled by `YearFunctionOptimizationAnalyzer`. Threshold configurable via `doctrine_doctor.analyzers.function_on_predicate_column.min_execution_time_ms` (default `10ms`).
- `NotInSubqueryAnalyzer` (Performance): detects `<column> NOT IN (SELECT ...)` patterns that silently return zero rows whenever the subquery yields any `NULL` value, due to SQL three-valued logic (`x NOT IN (a, b, NULL)` evaluates to `UNKNOWN`, never `TRUE`). A frequent source of bugs that pass in tests but break in production. Suggests `NOT EXISTS`, `LEFT JOIN ... IS NULL`, or an explicit `IS NOT NULL` filter inside the subquery.
- `ImplicitTypeConversionAnalyzer` (Performance): detects predicates likely to trigger implicit type conversion in the engine — numeric columns compared to quoted string literals (e.g. `user_id = '42'`) or date/time columns compared to bare integer literals. Implicit conversion typically disables index usage on the column. Heuristics rely on column-name suffixes (`_id`, `_count`, `_amount`, `_at`, `_date`, `_time`, ...) and skip placeholders (`?`, `:param`) since the bound type is invisible from SQL text alone. Suggests binding parameters with the correct PHP type or explicit DBAL `Types::*`.
- `SQLInjectionInRawQueriesAnalyzer`: extended to detect tautology variants (`OR 1=1`, `OR '1'='1'`, `OR TRUE`) and `UNION SELECT` injection patterns; the `LIMIT`/`OFFSET` vector is now also analyzed for concatenated injection attempts that previously slipped past the WHERE-only scan.
- DBAL-only support: the bundle now boots in pure Doctrine DBAL applications that do not have `doctrine/orm` installed. A new `RemoveOrmServicesPass` compiler pass removes ORM-dependent services (the `EntityManager` decorator, `EntityMetadataProvider`, and every analyzer with an `EntityManagerInterface` dependency) when `doctrine.orm.entity_manager` is absent, so the container compiles cleanly and only DBAL-native analyzers stay active.
- `NPlusOneSqlAnalyzer`: pure-SQL N+1 detection that groups identical `SELECT` patterns from `QueryDataCollection` and flags any group above the threshold (default 3), without needing ORM metadata. Required so DBAL-only applications get N+1 coverage equivalent to the existing ORM-aware analyzer.
- `MissingTransactionOnBatchAnalyzer`: walks the query timeline tracking transaction state via `START`/`BEGIN`/`SAVEPOINT` and `COMMIT`/`ROLLBACK`/`RELEASE SAVEPOINT` markers, and flags N >= threshold (default 10) `INSERT`/`UPDATE`/`DELETE` statements executed outside any transaction. Wrapping them in a single transaction collapses N fsyncs into one for a 10-100x speedup on durable storage.
- `YearFunctionOptimizationAnalyzer`: now also detects SQLite `strftime('%Y'|'%m'|'%d'|'%H'|'%M'|'%S', col)` and standard SQL `EXTRACT(part FROM col)` patterns in WHERE clauses, mapping them back to the existing `YEAR`/`MONTH`/... reasoning. Previously the analyzer was MySQL-only.
- Optional AI Mate / MCP integration for `doctrine_doctor`: added a profiler collector formatter, an MCP tool (`doctrine-doctor-issues`), and a sanitization layer for issue hints, traces, and SQL snippets so profiler findings can be consumed safely by AI agents when `symfony/ai-symfony-mate-extension` is installed in the host Symfony application.
- `QueryCachingOpportunityAnalyzer`: added `Doctrine 2LC Opportunity` detection for repeated fast `SELECT` entity-load patterns with varying parameter sets, plus a dedicated suggestion template and configuration thresholds for second-level cache candidates.

### Changed

- **BC**: `doctrine/orm` moved from `require` to `require-dev` + `suggest`. Installing `ahmed-bhs/doctrine-doctor` no longer pulls `doctrine/orm` transitively. Projects that depended on this transitive install must add `doctrine/orm` to their own `composer.json`. ORM-specific analyzers (N+1 via metadata, eager-loading mapping, partial objects, etc.) are silently disabled when `doctrine/orm` is absent.

### Fixed

- `RemoveOrmServicesPass`: when the host application does not configure `doctrine.orm.entity_manager`, also removes `PartialObjectAnalyzer`, whose `SELECT PARTIAL u.{...}` recommendation is unusable in pure DBAL and surfaced as a false positive on `SELECT *` queries.
- `TransactionBoundaryAnalyzer`: now recognizes Doctrine-quoted `"START TRANSACTION"` / `"COMMIT"` markers and treats `SAVEPOINT`/`RELEASE SAVEPOINT` as begin/commit so nested- and unclosed-transaction detection works in DBAL applications that call `$conn->beginTransaction()` directly.
- `EntityManagerClearAnalyzer`: now inspects query backtraces and only flags sequential `INSERT`/`UPDATE`/`DELETE` operations when at least one frame originates from the Doctrine ORM (`EntityManager`, `UnitOfWork`, `EntityRepository`, `ServiceEntityRepository`). Pure-DBAL batches no longer get a misleading `EntityManager::clear()` recommendation.
- `JoinTypeConsistencyAnalyzer` / `UnusedEagerLoadAnalyzer`: only fire on aggregations / many-JOIN queries when the FROM table is mapped in the ORM metadata. This silences `JOIN type may cause incorrect results` and `Unused eager loading` alerts on pure-DBAL queries over tables that are not ORM-managed.
- `SQLInjectionInRawQueriesAnalyzer` / `InjectionPatternDetector` / `QueryBuilderPatternDetector`: whitelist short clean `LIKE` / `WHERE` literal values (<=64 chars, no SQL meta-tokens) so hardcoded filter values like `WHERE country = 'FR'` or `LIKE '%abc%'` are no longer reported as SQL injection. Real concatenation attacks (literals containing `OR`/`AND`/`UNION`/`SELECT`/`DROP`/`--`/`;`, or suspiciously long values) still trigger the issue.
- `FindAllAnalyzer`: skips queries with `GROUP BY`/`HAVING` clauses and aggregate functions (`COUNT`, `SUM`, `AVG`, `MIN`, `MAX`) in the SELECT list - these are analytic queries by design, not unrestricted `findAll()` patterns.

- `DoctrineCacheAnalyzer`: the YAML-based scan now detects missing `metadata_cache_driver`, `query_cache_driver`, and `result_cache_driver` keys inside an existing `when@prod` section, not only the explicit `type: array` case. Previously, a `when@prod` block that omitted these keys entirely was silently ignored, causing the critical performance issue (entity metadata reparsed on every request, -50 to -80%) to go unreported in dev. The absence of `when@prod` altogether is still not flagged to avoid false positives on projects using split `config/packages/prod/` files.
- Added `missing_cache_production.php` suggestion template used for the new "not configured" issues, distinct from `array_cache_production.php` which covers the explicit array cache case.
- `OrderByWithoutLimitAnalyzer`: fast queries (below `min_execution_time_ms`) with a FK equality predicate in the WHERE clause (e.g. `WHERE deposit_request_id = ?`) are now silently skipped. These are aggregate-child collections whose size is bounded by the parent entity lifecycle, not by data volume. If the query ever degrades (execution time exceeds the threshold), the alert re-enables automatically.
- `FinalEntityAnalyzer`: added early-return guard when `enable_native_lazy_objects` (PHP 8.4 ghost objects) is active. Ghost objects decorate rather than subclass the entity, so `final` classes are safe — the previous behavior produced false-positive CRITICAL issues on PHP 8.4 projects.

### Security

- `QueryData` serialization: bound parameters flagged as sensitive (passwords, tokens, API keys, secrets, etc.) are now redacted before the `QueryData` DTO is serialized into the profiler payload, preventing credential leakage through the Symfony Web Profiler cache and any downstream MCP/AI integrations that consume profiler data.
- `PhpTemplateRenderer`: template names are now restricted to a strict allowlist regex, and the resolved template path is confined to the bundle's `Template/Suggestions/` directory via `realpath()` comparison. Closes a path-traversal vector where a malicious template name (e.g. `../../etc/passwd`) could escape the suggestions directory.
- Bounded resource usage in the DBAL-only autoload path: capped iteration counts, recursion depth, and intermediate buffer sizes in the SQL parsers and injection-pattern detectors so a hostile or pathological query can no longer exhaust memory or stall the profiler thread. Hardens the bundle against DoS via crafted SQL when the profiler is exposed in dev environments.

## [2.8.6] - 2026-04-25

### Fixed

- `ColumnTypeAnalyzer`: added configurable `excluded_fields` list (default: `mimeType`, `contentType`, `mediaType`, `fileType`) to prevent false enum opportunity alerts on MIME-type fields that match enum patterns but are not enums.
- `OrderByWithoutLimitAnalyzer`: added configurable `min_execution_time_ms` threshold (default: `10ms`); array-result queries below the threshold are now flagged as `info` instead of `warning`, with a description warning that production data growth will degrade performance.
- `OrderByWithoutLimitAnalyzer`: improved suggestion template for bounded array-result queries (WHERE clause present) — now recommends adding an index on the ORDER BY column, adding `setMaxResults`, or suppressing the alert via config when the collection is guaranteed small.
- `GetReferenceAnalyzer`: removed wildcard `*_id` column patterns that caused false positives on FK columns (e.g. `deposit_request_id`). Detection is now restricted to strict `id` primary key columns only, since FK columns return collections and are not candidates for `getReference()`.
- `DoctrineDoctorDataCollector`: bootstrap entry points (`index.php`, `autoload_runtime.php`, `autoload.php`) are now excluded when searching for the first application frame in `exclude_paths` filtering. Previously these files appeared at the bottom of every backtrace and short-circuited vendor exclusion for framework-internal queries (e.g. EasyAdmin entity loading).

## [2.8.0] - 2026-03-29

### Added

- New `InheritanceStrategyAnalyzer` family: detects invalid or risky inheritance mappings, including missing discriminator maps in STI, sparse STI tables, unsupported OneToMany associations on mapped superclasses, non-root `#[InheritanceType]` declarations, non-nullable subclass columns in STI, deep CTI hierarchies, and thin CTI subclasses.
- New `UniqueEntityWithoutDatabaseIndexAnalyzer`: detects `#[UniqueEntity]` constraints that are not backed by a database `UNIQUE` index, including Symfony validation metadata declared with attributes, YAML, and XML.
- New `DenormalizedAggregateWithoutLockingAnalyzer`: detects denormalized aggregate fields updated alongside collections without optimistic or pessimistic locking.
- Mutable datetime detection in `ColumnTypeAnalyzer`: flags mutable Doctrine date/time column types and suggests immutable equivalents to avoid silent state corruption.
- New `EagerLoadingMappingAnalyzer`: detects associations declared with `fetch: 'EAGER'` in entity mapping and suggests deferring fetch strategy decisions to queries.
- New `GedmoExtensionPerformanceAnalyzer`: detects entities using Gedmo `Loggable` or `Translatable` patterns that implicitly generate extra database queries.
- New `LazyGhostObjectsDisabledAnalyzer`: detects Doctrine ORM configurations where `enable_lazy_ghost_objects` is not enabled on supported Symfony versions.
- New `ManyToManyWithExtraColumnsAnalyzer`: detects ManyToMany join tables containing extra columns and recommends promoting them to an explicit join entity.
- New `MissingVersionFieldForConcurrencyAnalyzer`: detects entities involved in concurrent write patterns without an `#[ORM\Version]` field for optimistic locking.
- New `FlushInEventListenerAnalyzer`: detects `flush()` calls inside Doctrine lifecycle callbacks that can trigger re-entrant UnitOfWork computation or infinite loops.

### Changed

- Split the analyzer contract into dedicated query and metadata interfaces, enabling metadata-based analyzers without changing existing integration points.
- `UniqueEntityWithoutDatabaseIndexAnalyzer` now supports Symfony validation metadata declared in YAML and XML in addition to PHP attributes.
- Reduced NPath complexity in `HardcodedDatabaseCredentialsAnalyzer` and `UniqueEntityWithoutDatabaseIndexAnalyzer`.
- Improved the contribution and analyzer documentation around the detection pipeline and metadata analyzer workflow.

### Fixed

- `MissingIndexAnalyzer`: no longer reports a false positive when the relevant index is already used.
- Prevented XSS in profiler backtrace JSON output.
- Resolved CI regressions around ECS, PHPMD, and template validation, including complexity cleanup in `LazyGhostObjectsDisabledAnalyzer`.
- Added dedicated tests for `MetadataAnalyzerTrait` and the split analyzer interface contract.

### References

- Related PRs: #76, #77, #78, #79, #80, #81, #82, #97, #98, #99, #100.

## [2.7.3] - 2026-03-12

### Added

- New `OverprivilegedDatabaseUserAnalyzer`: detects privileged, empty, or passwordless database users and suggests switching to a least-privilege account.
- New `HardcodedDatabaseCredentialsAnalyzer`: detects database credentials embedded directly in DBAL configuration and suggests moving them to environment variables.
- Repeated lookup detection in `NPlusOneAnalyzer`: identifies repeated `findBy()`/`findOneBy()`-style lookups on non-key columns and suggests batching with `IN` queries or request-level caching.

### Changed

- `SensitiveDataExposureAnalyzer`: now also flags public getters that expose sensitive entity fields without explicit protection.
- `PropertyTypeMismatchAnalyzer`: now attaches concrete fix suggestions for PHP/Doctrine type mismatches, including nullability mismatches.
- `CollectionInitializationAnalyzer` suggestion template now uses the actual `mappedBy` value when available.

### References

- Related PRs: #69.

## [2.7.2] - 2026-03-12

### Fixed

- `CollectionInitializationAnalyzer`: now supports PHP constructor promotion when detecting collection initialization, fixing the false positive reported in issue `#67`.

### Changed

- Refactored collection initialization detection around dedicated initialization patterns, including promoted properties.
- Removed the duplicate regex-based `CollectionEmptyAccessAnalyzer` in favor of the AST-based collection initialization analysis path.

### References

- Related issues: #67.
- Related PRs: #68.

## [2.7.1] - 2026-03-11

### Fixed

- `SQLInjectionInRawQueriesAnalyzer`: now detects unparameterized literals in WHERE clauses of raw SQL queries as an injection risk, instead of only flagging active attack patterns.
- `DQLInjectionAnalyzer`: now detects Doctrine-generated SQL with concatenated literals and empty bound parameters, indicating unsafe DQL string concatenation.

## [2.7.0] - 2026-03-11

### Added

- New `OneToOneInverseSideAnalyzer`: detects bidirectional OneToOne `mappedBy` sides that silently force Doctrine to execute N+1 queries on every load, even when the relation is never accessed. Suggests flipping the owning side, going unidirectional, or using a fetch join.
- Configuration node for `one_to_one_inverse_side` analyzer.

### Changed

- `CompositeKeyComplexityAnalyzer`: use `ShortClassNameTrait`, proper return types, and `MappingHelper` for Doctrine 2/3/4 compatibility.

### References

- Related PRs: #66.

## [2.6.0] - 2026-03-10

### Added

- New `CompositeKeyComplexityAnalyzer`: detects entities using composite primary keys that limit Doctrine ORM features (no `getReference()`, slower identity map, complex FK mappings). Severity: WARNING for 2 columns, CRITICAL for 3+ or when referenced by other entities.
- Configuration node for `composite_key_complexity` analyzer.

## [2.5.1] - 2026-03-10

### Fixed

- Hardened all suggestion templates against incomplete context, null values, and division by zero. Templates no longer crash on missing keys or unexpected types.
- Added tests ensuring every template renders without exception with an empty context.

## [2.5.0] - 2026-03-10

### Changed

- `OnDeleteCascadeMismatchAnalyzer` now assigns CRITICAL severity for `orm_cascade_db_setnull` and `orm_orphan_db_setnull` mismatches (previously WARNING).
- Suggestion templates for `on_delete_cascade_mismatch` now render context-aware code snippets per mismatch type instead of a generic template.

## [2.4.0] - 2026-03-10

### Added

- New `JoinColumnNonPrimaryKeyAnalyzer`: detects associations where `referencedColumnName` points to a non-primary-key column, which causes incorrect lazy-loading proxy behavior.
- New `DuplicatePrivateFieldInHierarchyAnalyzer`: detects private fields with the same name in an entity and its mapped parent classes, which triggers MappingException or unpredictable Collection filtering.
- Configuration nodes for `join_column_non_primary_key`, `duplicate_private_field_in_hierarchy`, `overprivileged_database_user`, and `hardcoded_database_credentials` analyzers.

### References

- Related PRs: #63.

## [2.3.0] - 2026-03-08

### Fixed

- DivisionByZero premature dedup, PHPDoc return type, blameable template duplicates.
- N+1 descriptions, removed fictitious `ORM\BatchFetch`, fixed `isVendorCode` detection.
- False positives across 8 analyzers.
- SQL injection detection heuristics.
- PHPStan and PHPMD violations: unused constant, type assertions, short variable rename.

### Changed

- Use Webmozart Assert instead of native assert for type narrowing.
- Analyzer and suggestion wording polish.
- Analyzer config values made user-configurable with config coverage gaps fixed.

### References

- Related PRs: #61.

## [2.2.2] - 2026-03-04

### Changed

- Refined profiler tab navigation labels with dedicated icon/label/count markup for clearer readability.
- Updated suggestion action labels in the issue panel (`Suggested Fix`, `Hide suggestion`).
- Reduced tab control height and tightened spacing for a denser profiler header layout.

### Fixed

- Improved dark theme colors for the **Slowest Queries** table (header, rows, hover states, SQL block, and action button contrast).
- Harmonized light-mode `issue-body` background color to `#fffefc` for better visual consistency.
- Removed tab top-accent hover artifacts and ensured tabs fill the full available row width.

## [2.2.1] - 2026-03-04

### Fixed

- `doctrine_doctor.enabled` now supports Symfony parameter placeholders (e.g. `%kernel.debug%`) by resolving the root `enabled` config before strict tree validation.
- Added regression coverage for string boolean values and `%kernel.debug%` placeholder handling in DI extension tests.

## [2.2.0] - 2026-03-04

### Changed

- Removed "Show detailed rationale" toggle button from suggestion panels.
- Removed SVG icons from suggestion headers for consistent compact grid layout.
- Removed "Suggested Fix:" prefix from Performance suggestion titles.
- Renamed default suggestion title from "Code Quality Suggestion" to "Suggestion".
- Bumped PHPMD CouplingBetweenObjects threshold to 25.

## [2.1.3] - 2026-03-04

### Fixed

- PHPStan `isset.initializedProperty` error: use `ReflectionProperty::isInitialized()` for readonly property check after unserialization.
- Missing `rel="noopener noreferrer"` on external Doctrine documentation link (`target="_blank"`).
- Duplicate deduplication key normalization applied per-source before fallback selection.

### Changed

- Softer color palette for `.alert-warning`, `.alert-danger`, and `.dd-suggestion-meta-intro` blocks (less aggressive text contrast).
- Reduced font-size, padding, and margin across alert and suggestion-meta blocks for a more compact profiler panel.

## [2.1.2] - 2026-03-03

### Added

- Prism.js syntax highlighting in profiler suggestion code blocks (with line numbers support and copy actions).

### Changed

- Profiler panel refactored: large inline CSS/JS moved to dedicated Twig partials for maintainability.
- Issue descriptions in profiler normalized to a compact, impact-focused format for better readability.
- Profiler UI/UX theme refreshed (softer paper-like palette, spacing/typography cleanup, action controls restyled, issue/suggestion block organization improved).

### Fixed

- Circular interface inheritance between `IssueInterface` and `DeduplicatableIssueInterface`.
- Collector serialization edge case: stats can be computed from serialized profiler data without runtime failure.
- Profiler JavaScript resilience when Prism is unavailable (guarded highlighting path).
- Template code rendering safety for apostrophes/quotes in dynamic snippets.
- Deduplication contract checks hardened in tests and CI static-analysis regressions resolved.

### References

- Related PRs: #47, #48, #49, #50, #51, #52, #53, #55, #56, #57, #58, #59.

## [2.1.1] - 2026-02-25

### Fixed

- Early return in extension when bundle is disabled: no longer registers Twig paths or loads services unnecessarily (by @ClementDuverge in #43)
- Validate issue/suggestion class types before instantiation in `IssueReconstructor` (#32)

### Added

- Tests for extension enabled/disabled behavior (#44)

### References

- Related PRs: #32, #43, #44.

## [2.1.0] - 2026-02-24

### Fixed

- Wrap plain text suggestions in `<pre><code>` to prevent entity encoding
- Enable native lazy objects for Doctrine ORM test EntityManager

### Added

- Symfony 8 compatibility

### Changed

- Widen `webmozart/assert` constraint to support v2.x
- Remove unused `bitbag/coding-standard` dependency

### References

- Related PRs: #10.

## [2.0.0] - 2026-02-20

### Breaking Changes

- PHP ^8.4 minimum
- `doctrine/doctrine-bundle` ^3.0 (drop ^2.x)
- `doctrine/orm` ^3.0|^4.0 (drop ^2.x)
- `webmozart/assert` ^1.12

### Added

- CartesianProductAnalyzer: dedicated O(n^m) detection for queries with multiple unrelated JOINs

### Fixed

- Profiler suggestion rendering: inject `PhpTemplateRenderer` into `IssueReconstructor` so template rendering works after Symfony profiler deserialization
- `SafeContext::offsetGet()` now returns `null` for missing keys instead of throwing, enabling safe array destructuring in templates with optional context variables
- Nullable constructor parameters causing 93 PHPStan errors
- Missing `trigger_location` in `eager_loading` template
- Wrong key in `left_join_with_not_null` template (`table_name` -> `entity`)
- Segfault in FrankenPHP worker mode
- N+1 collection-aware suggestions with trigger location

### Changed

- Codebase migrated to PHP 8.4 via Rector (`#[\Override]`, typed constants, `array_find()`)
- PHPMD upgraded to 3.x-dev (PHP 8.4 support)
- Removed `ini_set('memory_limit')` runtime manipulation
- CI: PHP 8.4 only

### Removed

- PHP 8.2 / 8.3 support
- `doctrine/doctrine-bundle` ^2.x support
- `doctrine/orm` ^2.x support

### Performance

- GetReferenceAnalyzer: SQL parsing cache (159ms -> 31ms)
- Cache warmup on unique SQL patterns only

### References

- Related PRs: #7, #8.

## [1.0.0] - Initial Release

### Added

- 90+ specialized analyzers for Doctrine ORM
- Integration with Symfony Web Profiler
- Real-time performance analysis during development
- N+1 query detection with backtrace
- Missing index detection
- Security vulnerability scanning
- DQL/SQL injection detection
- Query optimization suggestions
- Zero-configuration setup
