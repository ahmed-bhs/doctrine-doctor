---
layout: default
title: Analyzers Catalog
parent: User Guide
nav_order: 2
---

# Analyzer Reference Documentation

---

## 1. Overview

Doctrine Doctor implements **100 specialized analyzers** organized into four categories that detect Doctrine ORM anti-patterns and performance issues.

### 1.1 Severity Classification

| Severity | Impact | Examples |
|----------|---------|----------|
| **Critical** | Security/data-loss/severe runtime risk | SQL injection, dangerous cascade |
| **Warning** | Important performance/integrity/config issues | N+1 patterns, missing indexes |
| **Info** | Optimization and maintainability recommendations | Naming and design improvements |

---

## 2. Analyzer Taxonomy

### 2.1 Distribution by Category

![Analyzer Categories Distribution](../images/categories.png)

### 2.2 Detection Methods

- **Runtime Analysis**: Query pattern recognition and request context in the Symfony Web Profiler
- **Static Analysis**: Application source and Doctrine mapping checks in `doctrine:doctor:analyze`
- **Database Audits**: Live database schema and configuration checks, opt-in with `--with-database`

See [Profiler and CI Checks](execution-modes) to choose how to run these checks.

---

## 3. Performance Analyzers

### 3.1 Category Overview

Performance analyzers detect patterns that degrade application responsiveness, increase database load, or consume excessive system resources.

**Total**: 33 analyzers
**Average Impact**: 10-1000x performance improvement when resolved

### 3.2 Key Performance Analyzers

#### 3.2.1 NPlusOneAnalyzer

- **Severity**: Critical
- **Purpose**: Detects N+1 query problems (1 initial query + N lazy-loaded queries)
- **Detection**: Query signature matching and execution pattern analysis
- **Impact**: 90-99% query reduction when fixed

#### 3.2.2 MissingIndexAnalyzer

- **Severity**: Critical
- **Purpose**: Identifies queries doing full table scans, and indexes that read many rows the WHERE then discards
- **Detection**: Database EXPLAIN plan analysis. On MySQL and MariaDB, an index whose rows the WHERE mostly discards (`filtered` at or below `inefficient_index_max_filtered_percent`, 10% by default, over `min_rows_scanned` rows) is reported as an inefficient index, with a composite index covering the filtered columns
- **Impact**: 10-1000x performance improvement
- **Limit**: plain EXPLAIN gives estimates. Row estimates gone wrong (a nested loop scanning its inner table thousands of times) and sorts spilling to disk only show in `EXPLAIN ANALYZE`, which Doctrine Doctor does not run

#### 3.2.3 FlushInLoopAnalyzer

- **Severity**: Critical
- **Purpose**: Finds EntityManager::flush() calls inside loops
- **Detection**: Call stack trace analysis
- **Impact**: 10-100x improvement by batching operations

#### 3.2.4 SlowQueryAnalyzer

- **Severity**: Warning
- **Purpose**: Flags queries exceeding execution time threshold
- **Detection**: Direct execution time measurement
- **Next step**: its suggestion lists what to look for in `EXPLAIN ANALYZE`: `Rows Removed by Filter`, a sort index read for a LIMIT, a `Join Filter` with OR, a `Nested Loop` with wrong estimates, a sort spilling to disk

#### 3.2.5 HydrationAnalyzer

- **Severity**: Info
- **Purpose**: Detects inefficient result set hydration
- **Impact**: 50-80% memory reduction

#### 3.2.6 CartesianProductAnalyzer

- **Severity**: Critical
- **Purpose**: Detects cartesian product risks caused by joining multiple collections
- **Detection**: Correlates multi-collection JOIN patterns with grouped N+1 collection behavior. A collection counts when it is LEFT JOINed, or INNER JOINed with its columns selected (a fetch join); an INNER JOIN that only filters is left out
- **Impact**: Prevents row explosion, duplicate hydration, memory spikes, and severe slowdowns
- **Example**: Joining multiple to-many associations in one query creates `N x M` result multiplication

#### 3.2.7 OrAcrossJoinedTablesAnalyzer ("ugly OR")

- **Severity**: Warning, Critical from `critical_execution_time_ms` (100 ms)
- **Purpose**: Detects a WHERE whose OR branches filter different joined tables, such as `s.user_id = :user OR m.id = :user`
- **Detection**: SQL text of the outer query. ORs inside a subquery, a join condition or a string are ignored
- **Impact**: The database can only test the OR on joined rows, so no index narrows the join first. Moving each branch into an `IN` subquery lets each table use its index

> Note: `MissingIndexAnalyzerConfig`, under `src/Analyzer/`, is intentionally absent from this catalog: it is a configuration object, not an analyzer.

---

#### 3.2.8 CollectionDeleteReinsertAnalyzer

- **Severity**: Warning
- **Purpose**: Detects a ManyToMany collection that Doctrine deletes and inserts again in full at flush, because it was replaced (`$this->tags = new ArrayCollection($tags)`) or cleared then filled again
- **Detection**: SQL of the request: `DELETE FROM join_table WHERE owner_id = ?`, then at least `min_reinserted_rows` single-row INSERTs into the same table for the same owner. The association is named from the mapping. A DELETE of one row, which an in-place change writes, is not reported
- **Impact**: Changing the loaded collection in place writes one DELETE per removed element and one INSERT per added one, instead of every row

#### 3.2.9 RedundantIndexAnalyzer

- **Severity**: Info
- **Runs in**: `doctrine:doctor:analyze` (CI), from the mapping
- **Purpose**: Detects an `#[ORM\Index]` whose columns another index of the same table already starts with, in the same order: a longer index, the primary key, or a unique index or column (`idx_customer (customer_id)` next to `idx_customer_status (customer_id, status)`)
- **Detection**: Reads the schema SchemaTool builds from the mapping, so duplicates DBAL already merges are not reported. Partial, prefix-length, full-text and spatial indexes are never compared. The indexes Doctrine adds for foreign keys are left alone
- **Impact**: The database writes both indexes on every INSERT, UPDATE and DELETE, and keeps both in memory, while one serves every lookup

#### 3.2.10 LargeInListAnalyzer

- **Severity**: Warning from `threshold` (1000) values, Critical from `critical_threshold` (10000)
- **Purpose**: Detects an IN list with thousands of values, what Doctrine writes for an array parameter bound to `IN (:ids)`: one placeholder per value
- **Detection**: SQL of the request. A subquery or a function call in the parentheses is not counted, nor are commas inside string literals. The same lookup with lists of other sizes is one issue
- **Impact**: The statement grows with the list and is planned again for each size. A prepared statement holds at most 65,535 parameters on PostgreSQL and on MySQL or MariaDB native prepares: past that the query fails. The suggestion selects the ids in a subquery, or sends them in chunks

### 3.3 Analyzer Summary Table

| Analyzer ID | Detection Method | Typical Impact | Configuration |
|-------------|------------------|----------------|---------------|
| NPlusOneAnalyzer | Query signature matching | 90-99% query reduction | `threshold: 5` |
| MissingIndexAnalyzer | EXPLAIN analysis | 10-1000x speedup | `slow_query_threshold: 50`, `inefficient_index_max_filtered_percent: 10` |
| SlowQueryAnalyzer | Execution time | Direct | `threshold: 100` (ms) |
| HydrationAnalyzer | Result set size | 50-80% memory reduction | `row_threshold: 99` |
| FlushInLoopAnalyzer | Trace analysis | 10-100x | `flush_count_threshold: 5` |
| EagerLoadingAnalyzer | JOIN count | Query optimization | `join_threshold: 4` |
| LazyLoadingAnalyzer | Proxy initialization | Query reduction | `threshold: 10` |
| DTOHydrationAnalyzer | Hydration mode | Memory + performance | — |
| CollectionCountedInPhpAnalyzer | Source scan of `analysis.source_dirs` | Collection loaded to be counted | `EXTRA_LAZY` or `COUNT()` |
| AggregateInPhpAnalyzer | Source scan of `analysis.source_dirs` | Sum computed in PHP over loaded entities | `SUM()` in DQL |
| CountInsteadOfExistsAnalyzer | Source scan of `analysis.source_dirs` | Count compared with zero to test existence | LIMIT 1 query |
| CollectionFilteredInPhpAnalyzer | Source scan of `analysis.source_dirs` | Whole collection loaded to keep some elements; `matching()` filters in SQL | `methods: [filter]` |
| BulkOperationAnalyzer | Entity count | 100-1000x | `threshold: 20` |
| BulkInsertAnalyzer | Single-row INSERTs into one table | Multi-row INSERT through DBAL; names the callbacks, listeners and generated ids it bypasses | `threshold: 100` |
| QueryCachingOpportunityAnalyzer | Cache statistics | 50-90% reduction | — |
| EntityManagerClearAnalyzer | Memory usage | Memory leak prevention | `batch_size_threshold: 50` |
| JoinOptimizationAnalyzer | JOIN complexity | Query simplification | `max_joins_recommended: 5`, `max_joins_critical: 8` |
| CartesianProductAnalyzer | Multi-collection JOIN analysis | Prevent row explosion | `n1_collection_threshold: 3` |
| OrAcrossJoinedTablesAnalyzer | OR on different joined tables in WHERE | Index usable before the join | `min_execution_time_ms: 10`, `critical_execution_time_ms: 100` |
| CollectionDeleteReinsertAnalyzer | DELETE of all join rows of an owner, then single-row INSERTs back | Only the changed rows written at flush | `min_reinserted_rows: 5` |
| LargeInListAnalyzer | IN list of thousands of bound values | Smaller statement; no failure past 65,535 parameters | `threshold: 1000`, `critical_threshold: 10000` |
| RedundantIndexAnalyzer | Declared index that another index of the table starts with (CI, from the mapping) | One index less to write on every change | — |
| SetMaxResultsWithCollectionJoinAnalyzer | LIMIT + JOIN | Incorrect results | — |
| HavingWithoutAggregateAnalyzer | HAVING on a grouped column, no aggregate, no OR | Rows filtered before grouping, with an index | — |
| OrderByRandomAnalyzer | `ORDER BY RAND()` / `RANDOM()` | Whole table sorted to keep a few rows | — |
| OrderByWithoutLimitAnalyzer | ORDER BY + full scan | Resource usage | — |
| FindAllAnalyzer | Unfiltered queries | Memory exhaustion | `threshold: 99` |
| YearFunctionOptimizationAnalyzer | Function in WHERE | Index usage | — |
| IneffectiveLikeAnalyzer | Leading wildcard | Full table scan | — |
| NPlusOneSqlAnalyzer | SQL-level N+1 detection | Query reduction | — |
| StructuralMissingIndexAnalyzer | WHERE columns vs declared indexes | Index coverage | — |
| DeepOffsetPaginationAnalyzer | Large OFFSET values | Scan cost grows with offset | — |
| PaginationWithoutOrderByAnalyzer | LIMIT without ORDER BY | Non-deterministic pages | — |
| OrderByNullableLeadingColumnAnalyzer | Nullable leading sort key | Rows skipped per platform | — |
| FunctionOnPredicateColumnAnalyzer | Function wrapping a WHERE column | Index not usable | — |
| ImplicitTypeConversionAnalyzer | Text column compared to a number or to an integer-bound DQL parameter (column types from Doctrine metadata) | Index not usable: per-row cast on MySQL/MariaDB, error on PostgreSQL | — |
| NotInSubqueryAnalyzer | `NOT IN` with a subquery | NULL semantics and cost | — |
| MissingTransactionOnBatchAnalyzer | Unwrapped batch writes | Per-statement commits | — |
| EagerLoadingMappingAnalyzer | `fetch: 'EAGER'` in mapping | Unrequested joins | — |
| GedmoExtensionPerformanceAnalyzer | Gedmo Loggable / Translatable | Extra writes and joins | — |
| GetReferenceAnalyzer | Full load where a reference suffices | Avoidable queries | — |

**Internal Parser Utilities** (not directly user-facing):
| SqlAggregationAnalyzer | Aggregation function analysis | Query optimization | Internal |
| SqlConditionAnalyzer | WHERE/ON clause analysis | Index effectiveness | Internal |
| SqlPerformanceAnalyzer | SQL pattern analysis | Performance insights | Internal |

---

## 4. Security Analyzers

### 4.1 Category Overview

Security analyzers detect vulnerabilities aligned with **OWASP Top 10** and Doctrine-specific attack vectors.

**Total**: 7 analyzers
**OWASP Coverage**: A02:2021 (Cryptographic Failures), A03:2021 (Injection), A05:2021 (Security Misconfiguration)

### 4.2 Key Security Analyzers

#### 4.2.1 DQLInjectionAnalyzer

- **Severity**: Critical
- **OWASP**: A03:2021 Injection
- **Purpose**: Detects DQL injection vulnerabilities in string concatenation
- **Detection**: AST analysis of DQL string construction

#### 4.2.2 SQLInjectionInRawQueriesAnalyzer

- **Severity**: Critical
- **OWASP**: A03:2021 Injection
- **Purpose**: Finds SQL injection in native queries
- **Detection**: Native query pattern analysis

#### 4.2.3 SensitiveDataExposureAnalyzer

- **Severity**: Critical
- **OWASP**: A02:2021 Cryptographic Failures
- **Purpose**: Detects sensitive fields exposed in serialization
- **Detection**: Field pattern matching (password, token, secret, api_key)

#### 4.2.4 InsecureRandomAnalyzer

- **Severity**: Warning
- **Purpose**: Identifies insecure random number generation
- **Detection**: Usage of `rand()` in security contexts

#### 4.2.5 HardcodedDatabaseCredentialsAnalyzer

- **Severity**: Critical
- **Purpose**: Detects database credentials written directly into configuration instead of environment variables
- **Detection**: Hardcoded database URL in the connection configuration

#### 4.2.6 OverprivilegedDatabaseUserAnalyzer

- **Severity**: Warning
- **Purpose**: Flags a database user holding more privileges than the application needs
- **Detection**: Connection user inspection, including the empty-user case

#### 4.2.7 SQLInjectionInRawQueriesSourceAnalyzer

- **Purpose**: Finds unsafe raw SQL construction in application source code
- **Runs in**: `doctrine:doctor:analyze` (CI)
- **Note**: `SQLInjectionInRawQueriesAnalyzer` separately checks SQL captured from real requests in the profiler

---

## 5. Integrity Analyzers

### 5.1 Category Overview

Integrity analyzers detect code smells, anti-patterns, and violations of best practices that affect maintainability, readability, and adherence to Doctrine ORM conventions.

**Total**: 52 analyzers
**Focus**: Type safety, relationship consistency, lifecycle management, naming conventions

### 5.2 Key Analyzers

#### 5.2.1 Cascade analyzers

**Description**: Three dedicated analyzers, one per cascade rule, so each finding is reported once.

**Detects**:

1. `CascadeAllAnalyzer`: `cascade: ['all']` usage (most dangerous)
2. `CascadeRemoveOnIndependentEntityAnalyzer`: `cascade: ['remove']` on independent entities (potential data loss)
3. `CascadePersistOnIndependentEntityAnalyzer`: `cascade: ['persist']` on independent entities (wrong aggregate boundaries)

**Example Violation**:

```php
#[ORM\ManyToOne(targetEntity: Tag::class, cascade: ['remove'])] // Tag is independent!
private Tag $tag;
```

**Issue**: Deleting article would delete shared tag → data loss

---

#### 5.2.2 CascadeConfigurationAnalyzer

**Description**: Validates consistency between ORM cascade operations and database foreign key constraints.

**Violation Example**:

```php
/**
 * @ORM\OneToMany(targetEntity="Item", mappedBy="order", cascade={"remove"})
 */
private Collection $items;

// Database: ON DELETE SET NULL (mismatch!)
```

**Issue**: ORM expects cascade delete, database sets NULL → inconsistent state

---

#### 5.2.3 BidirectionalConsistencyAnalyzer

**Description**: Ensures symmetric mapping in bidirectional relationships.

**Violation**:

```php
class Order {
    /** @ORM\ManyToOne(targetEntity="Customer", inversedBy="orders") */
    private Customer $customer;
}

class Customer {
    /** @ORM\OneToMany(targetEntity="Order", mappedBy="wrongField") */
    //                                               ↑ Should be "customer"
    private Collection $orders;
}
```

---

#### 5.2.4 CursorPaginationWithoutTiebreakerAnalyzer

**Description**: Detects cursor (keyset) pagination sorted on a column that does not identify a row.

**Violation**:

```php
$qb->andWhere('l.createdAt < :lastCreatedAt')
   ->orderBy('l.createdAt', 'DESC')
   ->setMaxResults(50);
```

**Issue**: two entries created at the same second sit on both sides of a page boundary. With `<` the next page
skips the second one, with `<=` it shows the first one again. The fix adds a unique column, such as the id, last in
the ORDER BY and in the cursor: `l.createdAt < :lastCreatedAt OR (l.createdAt = :lastCreatedAt AND l.id < :lastId)`.
Doctrine ORM 3.7 `CursorPaginator` writes this condition from the ORDER BY, but does not add the tiebreaker itself.

**Detection**: a query with a LIMIT and no OFFSET, a `<`, `>`, `<=` or `>=` comparison on its first sort column, and
sort columns of the main table that cover neither the identifier, nor a unique column, nor a unique constraint (read
from the Doctrine mapping).

The same analyzer reports an OFFSET page (`setFirstResult()` above 0) whose ORDER BY, columns of other tables
included, does not identify a row of the main table (`offset_pagination_without_tiebreaker`). Rows that tie on the
sort have no order between them: from one page to the next the database can return them differently, and a row is
shown twice or never. The fix adds a unique column, such as the id, at the end of the ORDER BY. The first page alone
is not reported, nothing tells it from a top-N query.

---

#### 5.2.5 BulkWriteOnLoadedEntitiesAnalyzer

**Description**: Detects a bulk UPDATE or DELETE (DQL bulk query or native SQL) on a table whose entities the same
request already loaded. Runs in the profiler.

**Violation**:

```php
$products = $repository->findBy(['archived' => true]);
$em->createQuery('UPDATE Product p SET p.stock = 0 WHERE p.archived = true')->execute();
```

**Issue**: the query bypasses the unit of work, so the loaded `Product` objects keep their old stock for the rest of
the request, and a later flush can write it back. The fix calls `$em->clear()` or `$em->refresh()` after the bulk
write, or runs it before loading the entities.

**Detection**: a SELECT returning the columns of a mapped table, followed by an UPDATE or DELETE on that table whose
WHERE is not only the identifier (and version) columns, the shape of a unit of work write. Bulk shifts issued by Gedmo
Tree are skipped: Gedmo updates the loaded nodes itself.

#### 5.2.6 EmbeddableConstructorValidationAnalyzer

**Description**: Detects an embeddable whose constructor rejects invalid values (`throw`, `Assert::`, `assert()`).
Runs in CI.

**Issue**: Doctrine creates embeddables without calling their constructor when it loads them, so a row written by a
migration or native SQL comes back as a value object the constructor would have refused. The fix is a custom DBAL type
for a one-column value, or a `postLoad` check on the entity for a multi-column one.

#### 5.2.7 NullableBooleanAnalyzer

**Description**: Detects a boolean column mapped as nullable. Runs in CI.

**Issue**: true, false and NULL make three states, and nothing says what NULL means. The fix is a backed enum that
names each state, or a required boolean with a default.

#### 5.2.8 WritableEntityOnViewAnalyzer

**Description**: Detects an entity mapped on a database view without `readOnly: true`. Database audit: runs in CI with
`--with-database`.

**Issue**: the unit of work still tracks changes on the entity and sends an UPDATE at the next flush, which the
database rejects or, for a simple updatable view, writes into the tables behind it.

---

#### 5.2.9 WriteWithoutWhereAnalyzer

- **Severity**: Critical for a DELETE, Warning for an UPDATE
- **Runs in**: the Symfony Web Profiler
- **Purpose**: Detects an UPDATE or DELETE without a WHERE clause, which applies to every row of the table. It usually comes from a QueryBuilder that adds its WHERE only when a filter is set
- **Not reported**: a multi-table write filtered by its JOIN, a DELETE with a LIMIT (a purge in batches), and the temporary tables Doctrine writes for a bulk query on class table inheritance
- **Suggestion**: return early on an empty filter instead of writing every row

### 5.3 Integrity Analyzer Summary

| Analyzer | Focus Area | Violation Type | Impact |
|----------|------------|----------------|--------|
| BidirectionalConsistencyAnalyzer | Relationship symmetry | Mapping error | ORM malfunction |
| CascadeConfigurationAnalyzer | Aggregate consistency | ORM/DB mismatch | Data corruption |
| CursorPaginationWithoutTiebreakerAnalyzer | Cursor and OFFSET pagination | Non-unique sort key | Rows skipped or repeated between pages |
| FlushInLoopCodeAnalyzer | Source scan of `analysis.source_dirs` | `flush()` in a loop, no `clear()` in the method | Each turn slower, memory grows (commands included) |
| CounterUpdatedInPhpAnalyzer | Source scan of `analysis.source_dirs` | `setX(getX() + 1)` then flush, no lock | Concurrent changes lost |
| QueryBuilderConditionReplacedAnalyzer | Source scan of `analysis.source_dirs` | `where()` or `having()` after a condition | Filter dropped, rows returned that should not be |
| BulkWriteOnLoadedEntitiesAnalyzer | Identity map | Bulk write behind the unit of work | Stale entities, old values written back |
| EmbeddableConstructorValidationAnalyzer | Value objects | Validation skipped on load | Invalid value objects from the database |
| NullableBooleanAnalyzer | Mapping | Three-state boolean | NULL read as false |
| WritableEntityOnViewAnalyzer | Mapping | View not read-only | Flush fails or writes through the view |
| CascadeAllAnalyzer | Explicit design | Over-automation | Unintended side effects |
| CascadePersistOnIndependentEntityAnalyzer | Aggregate boundaries | Wrong cascade scope | Data integrity |
| CascadeRemoveOnIndependentEntityAnalyzer | Entity independence | Improper deletion | Data loss |
| OrphanRemovalWithoutCascadeRemoveAnalyzer | Lifecycle management | Configuration inconsistency | Memory leak |
| MissingOrphanRemovalOnCompositionAnalyzer | Composition pattern | Missing cleanup | Orphaned records |
| OnDeleteCascadeMismatchAnalyzer | Layer consistency | ORM vs DB conflict | Undefined behavior |
| ForeignKeyMappingAnalyzer | Referential integrity | Primitive FK exposure | Architecture violation |
| TransactionBoundaryAnalyzer | ACID compliance | Transaction scope | Data inconsistency |
| EntityStateConsistencyAnalyzer | UnitOfWork pattern | State management | Sync issues |
| FinalEntityAnalyzer | Proxy compatibility | Non-final entities | Proxy failures |
| EmbeddableMutabilityAnalyzer | Value object | Mutable embeddables | Side effects |
| EmbeddableWithoutValueObjectAnalyzer | Value object pattern | Missing VO semantics | Design smell |
| MissingEmbeddableOpportunityAnalyzer | Cohesion | Scattered value objects | Maintainability |
| DecimalPrecisionAnalyzer | Type system | Precision loss | Financial errors |
| FloatForMoneyAnalyzer | Type system | Floating-point rounding | Calculation errors |
| FloatInMoneyEmbeddableAnalyzer | Value objects | Incorrect money handling | Financial bugs |
| PropertyTypeMismatchAnalyzer | Type safety | PHP↔DB type mismatch | Runtime errors |
| ColumnTypeAnalyzer | Column definitions | Wrong type usage | Data loss |
| CollectionInitializationAnalyzer | Object lifecycle | Uninitialized collections | Null pointer exceptions |
| TimestampableTraitAnalyzer | Trait conventions | Mutable or nullable timestamps | Unreliable audit trail |
| BlameableTraitAnalyzer | Trait conventions | Mutable or public author fields | Unreliable audit trail |
| SoftDeleteableTraitAnalyzer | Trait conventions | Mutable deletion timestamp | Unreliable soft deletes |
| PrimaryKeyStrategyAnalyzer | ID generation | Inefficient strategy | Performance issues |
| QueryBuilderBestPracticesAnalyzer | Code quality | Bad QueryBuilder patterns | Maintainability |
| EntityManagerInEntityAnalyzer | Architecture | Dependency injection | Architecture violation |
| EntityManagerInServiceAnalyzer | Architecture | Application class receives the EntityManager (`excluded_namespaces`) | Business code coupled to Doctrine |
| UnusedInverseSideAnalyzer | Association mapping | Inverse side of a to-many association that the application never reads | Sync code for nothing |
| TypeHintMismatchAnalyzer | Type safety | Type inconsistency | Runtime errors |
| NamingConventionAnalyzer | Code standards | Naming violations | Readability issues |
| WriteWithoutWhereAnalyzer | Bulk write (profiler) | UPDATE or DELETE without WHERE | Every row of the table changed or removed |
| NullComparisonAnalyzer | SQL semantics | `= NULL` instead of `IS NULL` | Silently empty results |
| MissingSoftDeleteFilterAnalyzer | Soft delete | `deletedAt` without an enabled SQL filter | Deleted rows shown again |
| EntityManagerUsedAfterFailureAnalyzer | Exceptions | EntityManager reused after a failed flush | "The EntityManager is closed" |
| MigrationStateAnalyzer | Migrations (`--with-database`) | Migrations not executed, mapping changed without a migration | Schema out of date, data dropped by a generated migration |
| RiskyMigrationAnalyzer | Migration files | DROP in up(), no down(), ORM used in a migration | Lost data, no rollback |
| FilteredFetchJoinAnalyzer | Fetch join | To-many collection fetch-joined and filtered in WHERE | Incomplete collection in memory |
| DivisionByZeroAnalyzer | Expression safety | Unguarded division | Runtime error |
| CompositeKeyComplexityAnalyzer | Identifier design | Composite primary key | Join and mapping complexity |
| JoinColumnNonPrimaryKeyAnalyzer | Referential integrity | Join column targets a non-primary key | Fragile association |
| JoinTypeConsistencyAnalyzer | Query semantics | Mixed JOIN types | Inconsistent result sets |
| OneToOneInverseSideAnalyzer | Association mapping | Inverse side of a OneToOne | Extra query per load |
| ManyToManyWithExtraColumnsAnalyzer | Relationship modelling | Join table carries extra columns | Should be an entity |
| MappedSuperclassAsTargetEntityAnalyzer | Association mapping | Association targets a mapped superclass | Unsupported by Doctrine |
| MappedSuperclassOneToManyAnalyzer | Association mapping | OneToMany on a mapped superclass | Unsupported by Doctrine |
| DuplicatePrivateFieldInHierarchyAnalyzer | Inheritance | Same private field redeclared in a subclass | Shadowed state |
| InheritanceTypeOnNonRootEntityAnalyzer | Inheritance | `InheritanceType` declared off the root | Ignored by Doctrine |
| ClassTableInheritanceDepthAnalyzer | Class Table Inheritance | Deep hierarchy | One JOIN per level |
| ClassTableInheritanceThinSubclassAnalyzer | Class Table Inheritance | Subclass adds almost no fields | JOIN cost for little data |
| SingleTableInheritanceSparseTableAnalyzer | Single Table Inheritance | Mostly-empty columns | Wasted storage |
| SingleTableInheritanceNullableColumnAnalyzer | Single Table Inheritance | Required subclass column | Created nullable, the database does not enforce it |
| PartialObjectAnalyzer | Hydration | Full entity loaded for a few fields | Unnecessary data transfer |
| FlushInEventListenerAnalyzer | Lifecycle | `flush()` inside a lifecycle callback, entity listener or Doctrine event listener | Nested unit of work; in `postFlush`, replayed collection deletions |
| MissingVersionFieldForConcurrencyAnalyzer | Concurrency | No `#[ORM\Version]` field | Lost updates |
| DenormalizedAggregateWithoutLockingAnalyzer | Concurrency | Denormalized aggregate without locking | Drifting totals |
| UniqueEntityWithoutDatabaseIndexAnalyzer | Constraints | `#[UniqueEntity]` with no UNIQUE index | Duplicates under concurrency |
| DiscriminatorColumnAnalyzer (length) | Inheritance mapping | Column too short for map | Unloadable rows |
| DiscriminatorColumnAnalyzer (index) | Single Table Inheritance | Unindexed discriminator | Full table scans |
| NullablePrimaryKeyAnalyzer | Identifier mapping | Nullable primary key | Deprecated since ORM 3.6 |
| StringDefaultExpressionAnalyzer | Column defaults | Raw SQL string default | Deprecated since ORM 3.6 |

---

## 6. Configuration Analyzers

### 6.1 Category Overview

Configuration analyzers inspect the Doctrine and database settings the application runs with, rather than the entities or the queries themselves.

**Total**: 8 analyzers

### 6.2 Key Configuration Analyzers

#### 6.2.1 TimeZoneAnalyzer

- **Purpose**: Detects timezone handling issues in datetime fields
- **Recommendation**: Use DateTimeImmutable with UTC timezone

#### 6.2.2 CharsetAnalyzer

- **Purpose**: Detects charset issues (recommends UTF8MB4)
- **Recommendation**: Standardize on `utf8mb4` to avoid truncation and multi-byte character loss

#### 6.2.3 CollationAnalyzer

- **Purpose**: Validates collation settings for proper sorting and comparisons
- **Detection Notes**:
  - MySQL/MariaDB: detects `utf8mb4_general_ci` vs `utf8mb4_unicode_ci` mismatches
  - MySQL/MariaDB: detects view columns whose collation differs from the connection collation. `CREATE VIEW` freezes the session collation into the literals of its definition, so comparing such a column against a literal raises error 1267 (_Illegal mix of collations_) — both operands share the same coercibility and MySQL cannot arbitrate. Only same-character-set differences are reported, since MySQL converts implicitly across character sets
  - PostgreSQL: detects `"C"` collation issues, libc vs ICU differences, FK collation mismatches
- **Recommendation**: Use consistent, platform-appropriate collations across related tables/columns. For views, either recreate them from a connection using the application collation, or pin the literals with an explicit `COLLATE` so the definition no longer depends on the creating session

#### 6.2.4 StrictModeAnalyzer

- **Purpose**: Ensures MySQL strict mode is enabled
- **Recommendation**: Enable strict mode to fail fast on invalid/truncated data instead of silent coercion

#### 6.2.5 InnoDBEngineAnalyzer

- **Purpose**: Validates InnoDB storage engine usage
- **Recommendation**: Prefer InnoDB for transactions, row-level locking, and foreign key support

#### 6.2.6 DoctrineCacheAnalyzer

- **Severity**: Critical / Warning
- **Purpose**: Detects suboptimal cache configuration — `ArrayCache` for metadata, query or result caching reparses and recompiles on every request
- **Note**: Reads the running configuration and only applies in the `prod` environment

#### 6.2.7 LazyGhostObjectsDisabledAnalyzer

- **Severity**: Info
- **Purpose**: Detects `enable_native_lazy_objects` explicitly disabled, which falls back to generated proxy classes; silent from DoctrineBundle 3.1, where native lazy objects are always on

#### 6.2.8 ConnectionPoolingAnalyzer

- **Purpose**: Reviews connection pool settings and reports when `max_connections` is unsuited to the workload

### 6.3 Configuration Summary

| Focus Area | Analyzers | Key Recommendations |
|------------|-----------|---------------------|
| Timezone | TimeZoneAnalyzer | Use UTC + DateTimeImmutable |
| Gedmo Traits | 3 analyzers | Proper trait configuration |
| Database Setup | 4 analyzers | UTF8MB4 charset + strict mode + InnoDB |

---

## 7. Configuration

### 7.1 Basic Configuration

```yaml
doctrine_doctor:
    enabled: true
    profiler:
        show_in_toolbar: true
        show_debug_info: false
```

### 7.2 Analyzer Configuration

```yaml
doctrine_doctor:
    analyzers:
        n_plus_one:
            enabled: true
            threshold: 5
        slow_query:
            enabled: true
            threshold: 100  # milliseconds
        missing_index:
            enabled: true
            slow_query_threshold: 50
```

### 7.3 Enabling / Disabling Individual Analyzers

```yaml
doctrine_doctor:
    analyzers:
        n_plus_one:
            enabled: true
        dql_injection:
            enabled: true
        strict_mode:
            enabled: true
```

## 8. Extensibility

### 8.1 Custom Analyzers

Create custom analyzers by implementing `AnalyzerInterface` for request-dependent query analysis, `StaticAnalyzerInterface` for source or mapping checks, or `DatabaseAuditAnalyzerInterface` for live database audits. `MetadataAnalyzerInterface` remains available for mapping checks and extends `StaticAnalyzerInterface`:

```php
// Query-based analyzer
use AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface;

final class CustomQueryAnalyzer implements AnalyzerInterface
{
    public function analyze(QueryDataCollection $queries): IssueCollection
    {
        // Detection logic based on captured SQL queries
    }
}

// Metadata-based analyzer
use AhmedBhs\DoctrineDoctor\Analyzer\Concern\MetadataAnalyzerTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;

final class CustomMetadataAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    public function analyzeMetadata(): IssueCollection
    {
        // Detection logic based on Doctrine metadata or database connection
    }
}
```

### 8.2 Registration

```yaml
services:
    App\Analyzer\CustomAnalyzer:
        tags:
            - { name: 'doctrine_doctor.analyzer' }
```

---

**[← Back to Main Documentation]({{ site.baseurl }}/)** | **[Configuration →](../user-guide/configuration)**
