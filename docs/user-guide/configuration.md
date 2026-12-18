---
layout: default
title: Configuration
parent: User Guide
nav_order: 1
---

# Configuration Reference

---

## 1. Overview

Doctrine Doctor uses Symfony's configuration system. All configuration is placed in YAML files under `config/packages/`.

### 1.1 Configuration Locations

```text
config/
├── packages/
│   ├── dev/
│   │   └── doctrine_doctor.yaml         # Development-specific
│   └── doctrine_doctor.yaml              # All environments
```

### 1.2 Configuration Precedence

```text
Environment-specific (config/packages/dev/)
    ↓ overrides
Global (config/packages/)
    ↓ overrides
Bundle defaults (DependencyInjection/Configuration.php)
```

---

## 2. Configuration Structure

### 2.1 Complete Configuration Tree

```yaml
doctrine_doctor:
    # Master switch
    enabled: true|false

    # Only run for requests carrying this cookie (browser extension); null: every request
    activation_cookie: null|string

    analysis:
        exclude_third_party_entities: true|false
        exclude_paths: ['vendor/', 'var/cache/']
        # Application code read by the analyzers that check how the code uses Doctrine
        source_dirs: ['src']

    # Profiler integration settings
    profiler:
        show_in_toolbar: true|false
        show_debug_info: true|false

    debug:
        enabled: true|false
        internal_logging: true|false

    # Individual analyzer settings
    analyzers:
        analyzer_name:
            enabled: true|false
            # Analyzer-specific parameters
            threshold: <value>
            # ... additional parameters
```

### 2.2 Default Values

When no configuration file exists, Doctrine Doctor uses these defaults:

```yaml
doctrine_doctor:
    enabled: true

    analysis:
        exclude_third_party_entities: true
        exclude_paths: ['vendor/']

    profiler:
        show_in_toolbar: true
        show_debug_info: false

    debug:
        enabled: false
        internal_logging: false

    analyzers:
        # Performance
        n_plus_one:
            enabled: true
            threshold: 5

        slow_query:
            enabled: true
            threshold: 100  # milliseconds

        missing_index:
            enabled: true
            slow_query_threshold: 50
            min_rows_scanned: 1000
            explain_queries: true

        # ... (see section 5 for complete list)
```

---

## 3. Global Settings

### 3.1 Master Enable/Disable

```yaml
doctrine_doctor:
    enabled: true
```

**Type**: `boolean`
**Default**: `true`
**Description**: Global switch for the entire bundle. When `false`, all analyzers are disabled and the profiler panel is hidden.

**Use Cases**:

- Temporarily disable during debugging sessions
- Environment-specific deactivation (e.g., in staging)

**Example**:

```yaml
# config/packages/prod/doctrine_doctor.yaml
doctrine_doctor:
    enabled: false  # Disable in production
```

**Runtime switch**: `enabled` also accepts an env var. The services stay registered and the value is read on every request, so it can be flipped without `cache:clear`:

```yaml
when@dev:
    doctrine_doctor:
        enabled: '%env(bool:DOCTRINE_DOCTOR_ENABLED)%'
```

**Per-request switch with a cookie**: with `activation_cookie` set, Doctrine Doctor only records and analyzes the
requests that carry that cookie. The others cost nothing: no row counting, no panel, no toolbar icon. The browser
extension in [`browser-extension/`](../../browser-extension/README.md) adds a toolbar button that sets or removes the
cookie for the current site.

```yaml
when@dev:
    doctrine_doctor:
        activation_cookie: DOCTRINE_DOCTOR
```

### 3.2 Language

```yaml
doctrine_doctor:
    locale: fr
```

**Type**: `string`
**Default**: `en`
**Description**: Language of the profiler panel, the `doctrine:doctor:analyze` command, the issue titles and descriptions, and the suggestions. Available: `en`, `fr`. A text without a translation is shown in English.

Code examples are never translated, only the prose around them and the captions of the Before/After comparison. The command options and `--help` stay in English. The JSON output keeps the severity values (`critical`, `warning`, `info`) in English.

**Adding a language**: copy `translations/fr.php` to `translations/<locale>.php` and translate the values. A key holds the English text, with `%s` or `%d` where a value goes and `{name}` for a highlighted value; the translation must keep the same placeholders. A key starting with `note:` is a caption of a Before/After code comparison.

---

## 4. Analysis Configuration

### 4.1 Excluding Vendor Entities

```yaml
doctrine_doctor:
    analysis:
        exclude_third_party_entities: true
```

**Type**: `boolean`
**Default**: `true`
**Description**: Automatically excludes entities from the `vendor/` directory during analysis. This filters out third-party entities from Symfony, Doctrine, FOSUserBundle, and other vendor bundles to provide cleaner, more relevant reports focused on your application code.

**How it works**:

- Uses **path-based detection** (`/vendor/` in file path) - 100% reliable
- Filtering is **completely transparent** - no changes needed in your code
- Results are **cached per request** for optimal performance (~0.1ms overhead)

**Example**: With this enabled (recommended), entities like `Symfony\Component\Security\Core\User\User` or `FOS\UserBundle\Model\User` will be excluded from analysis, while your `App\Entity\User` will be analyzed normally.

**When to disable**: Only disable if you need to analyze vendor entity mappings or debug third-party bundle configurations.

### 4.2 Excluding Query Origins by Path

```yaml
doctrine_doctor:
    analysis:
        exclude_paths: ['vendor/', 'var/cache/']
```

**Type**: `array<string>`
**Default**: `['vendor/']`
**Description**: Excludes DBAL queries whose origin path contains one of these fragments.

---

## 5. Profiler Configuration

### 5.1 Profiler Visibility

```yaml
doctrine_doctor:
    profiler:
        show_in_toolbar: true
```

**Type**: `boolean`
**Default**: `true`
**Description**: Controls whether the "Doctrine Doctor" panel appears in the Symfony Profiler toolbar.

### 5.2 Analysis Timing

```yaml
doctrine_doctor:
    profiler:
        analysis_timing: auto
```

**Type**: `enum` (`auto`, `request`, `after_response`, `on_view`)
**Default**: `auto`
**Description**: When the runtime analysis of a profiled request runs.

| Value | Behaviour |
|-------|-----------|
| `request` | In `collect()`, before the response is sent. Blocks the request. |
| `after_response` | In `lateCollect()`. Only non-blocking on php-fpm, where `fastcgi_finish_request()` has already sent the response. |
| `on_view` | The request only stores its queries. The analysis runs when the profile is opened in the web debug toolbar (loaded asynchronously after the page) or the profiler, or with `bin/console doctrine:doctor:analyze-profile <token>`. Never blocks the request. |
| `auto` | `request` on the CLI (functional tests read the profile right away), `after_response` on php-fpm, `on_view` everywhere else (Apache mod_php, FrankenPHP worker mode, RoadRunner, Swoole). |

Deferred results are stored in `%kernel.cache_dir%/doctrine_doctor/analysis`, next to the profiler directory; stored profiles are never rewritten. The AI Mate tools read them there and run `doctrine:doctor:analyze-profile` for profiles that were never opened.

### 5.3 Debug Information

```yaml
doctrine_doctor:
    profiler:
        show_debug_info: false
```

**Type**: `boolean`
**Default**: `false`
**Description**: Displays internal debugging information (analyzer execution times, memory usage, service instances). **For development of Doctrine Doctor itself only.**

### 5.4 Internal Debug Mode

```yaml
doctrine_doctor:
    debug:
        enabled: false
        internal_logging: false
```

**Type**: `boolean`
**Defaults**: `false`
**Description**:

- `debug.enabled`: Enables contributor-oriented debug behavior.
- `debug.internal_logging`: Enables internal analyzer logs (can add noticeable overhead).

### 5.5 Enabling Query Backtraces

To see code location backtraces in Doctrine Doctor issues, enable Doctrine DBAL's backtrace collection:

```yaml
# config/packages/dev/doctrine.yaml
doctrine:
    dbal:
        profiling_collect_backtrace: true
```

**Type**: `boolean`
**Default**: `false`
**Description**: Enables collection of stack traces for SQL queries, allowing Doctrine Doctor to show exactly where in your code each issue originates.

**Note**: This is a Doctrine DBAL setting, not a Doctrine Doctor configuration. Add it to your `doctrine.yaml` file. Recommended for development environments only (minimal performance overhead ~2-5%).

---

## 6. Analyzer Configuration

### 6.1 Performance Analyzers

#### N+1 Query Analyzer

```yaml
doctrine_doctor:
    analyzers:
        n_plus_one:
            enabled: true
            threshold: 5
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `5` | Minimum duplicate query occurrences to trigger detection |

**Tuning Guide**:

- **Strict**: `threshold: 2` - Catch even minor N+1 issues
- **Balanced**: `threshold: 5` - Default, good signal-to-noise ratio
- **Permissive**: `threshold: 10` - Only major N+1 problems

---

#### Slow Query Analyzer

```yaml
doctrine_doctor:
    analyzers:
        slow_query:
            enabled: true
            threshold: 100
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `100` | Execution time threshold in milliseconds |

**Tuning by Environment**:

```yaml
# Local development (fast SSD)
threshold: 20

# Shared development server
threshold: 50

# Staging (production-like hardware)
threshold: 100
```

---

#### Missing Index Analyzer

```yaml
doctrine_doctor:
    analyzers:
        missing_index:
            enabled: true
            slow_query_threshold: 100
            min_rows_scanned: 1000
            explain_queries: true
            inefficient_index_max_filtered_percent: 10
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `slow_query_threshold` | integer | `100` | Minimum execution time (ms) to trigger EXPLAIN analysis |
| `min_rows_scanned` | integer | `1000` | Minimum rows scanned to recommend index |
| `explain_queries` | boolean | `true` | Execute EXPLAIN queries (requires database permissions) |
| `inefficient_index_max_filtered_percent` | float | `10` | MySQL/MariaDB: report a used index when the WHERE keeps this share of its rows or less (`filtered` column of EXPLAIN), over `min_rows_scanned` rows |

**Database Permission Requirements**:

```sql
-- MySQL: Ensure user can execute EXPLAIN
GRANT SELECT ON database.* TO 'app_user'@'localhost';

-- PostgreSQL: EXPLAIN requires SELECT permission
-- No additional permissions needed
```

**Performance Considerations**:

- `explain_queries: false` - Disable if database user lacks permissions or for performance
- Higher `min_rows_scanned` reduces false positives on small tables

#### Cursor Pagination Without Tiebreaker Analyzer

```yaml
doctrine_doctor:
    analyzers:
        cursor_pagination_without_tiebreaker:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

#### Bulk Write On Loaded Entities Analyzer

```yaml
doctrine_doctor:
    analyzers:
        bulk_write_on_loaded_entities:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

#### Embeddable Constructor Validation Analyzer

```yaml
doctrine_doctor:
    analyzers:
        embeddable_constructor_validation:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

#### Nullable Boolean Analyzer

```yaml
doctrine_doctor:
    analyzers:
        nullable_boolean:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

#### Writable Entity On View Analyzer (needs `--with-database`)

```yaml
doctrine_doctor:
    analyzers:
        writable_entity_on_view:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

#### OR Across Joined Tables Analyzer

```yaml
doctrine_doctor:
    analyzers:
        or_across_joined_tables:
            enabled: true
            min_execution_time_ms: 10
            critical_execution_time_ms: 100
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `min_execution_time_ms` | float | `10` | Queries faster than this are not reported |
| `critical_execution_time_ms` | float | `100` | From this execution time, the issue is critical instead of a warning |

---

#### Count Instead Of Exists Analyzer

```yaml
doctrine_doctor:
    analyzers:
        count_instead_of_exists:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Having Without Aggregate Analyzer

```yaml
doctrine_doctor:
    analyzers:
        having_without_aggregate:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Order By Random Analyzer

```yaml
doctrine_doctor:
    analyzers:
        order_by_random:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Large IN List Analyzer

```yaml
doctrine_doctor:
    analyzers:
        large_in_list:
            enabled: true
            threshold: 1000
            critical_threshold: 10000
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `1000` | Values in one IN list from which it is reported |
| `critical_threshold` | integer | `10000` | Values from which the issue is critical |

---

#### Write Without Where Analyzer

```yaml
doctrine_doctor:
    analyzers:
        write_without_where:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Flush In Loop (Code) Analyzer

```yaml
doctrine_doctor:
    analyzers:
        flush_in_loop_code:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Counter Updated In PHP Analyzer

```yaml
doctrine_doctor:
    analyzers:
        counter_updated_in_php:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### QueryBuilder Condition Replaced Analyzer

```yaml
doctrine_doctor:
    analyzers:
        query_builder_condition_replaced:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Redundant Index Analyzer

```yaml
doctrine_doctor:
    analyzers:
        redundant_index:
            enabled: true
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |

---

#### Collection Delete Reinsert Analyzer

```yaml
doctrine_doctor:
    analyzers:
        collection_delete_reinsert:
            enabled: true
            min_reinserted_rows: 5
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `min_reinserted_rows` | integer | `5` | Rows inserted back for one owner from which the rewrite is reported |

---

#### Hydration Analyzer

```yaml
doctrine_doctor:
    analyzers:
        hydration:
            enabled: true
            row_threshold: 99
            critical_threshold: 999
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `row_threshold` | integer | `99` | Rows to trigger warning severity |
| `critical_threshold` | integer | `999` | Rows to trigger "Critical" severity |

---

#### Flush in Loop Analyzer

```yaml
doctrine_doctor:
    analyzers:
        flush_in_loop:
            enabled: true
            flush_count_threshold: 5
            time_window_ms: 1000
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `flush_count_threshold` | integer | `5` | Minimum flush calls to detect loop pattern |
| `time_window_ms` | integer | `1000` | Time window (ms) to group flush calls |

---

#### Eager Loading Analyzer

```yaml
doctrine_doctor:
    analyzers:
        eager_loading:
            enabled: true
            join_threshold: 4
            critical_join_threshold: 7
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `join_threshold` | integer | `4` | Number of JOINs to trigger info/warning severity |
| `critical_join_threshold` | integer | `7` | Number of JOINs to trigger critical severity |

---

#### Lazy Loading Analyzer

```yaml
doctrine_doctor:
    analyzers:
        lazy_loading:
            enabled: true
            threshold: 10
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `10` | Minimum lazy load events to trigger detection |

---

#### Bulk Operation Analyzer

```yaml
doctrine_doctor:
    analyzers:
        bulk_operation:
            enabled: true
            threshold: 20
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `20` | Entity count to recommend DQL bulk operations |

**Recommendation**:

```php
// Below threshold: ORM is acceptable
foreach ($entities as $entity) {
    $em->remove($entity);
}
$em->flush();

// Above threshold: Use DQL
$qb->delete(Entity::class, 'e')
   ->where('e.status = :status')
   ->setParameter('status', 'inactive')
   ->getQuery()
   ->execute();
```

---

#### Entity Manager Clear Analyzer

```yaml
doctrine_doctor:
    analyzers:
        entity_manager_clear:
            enabled: true
            batch_size_threshold: 50
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `batch_size_threshold` | integer | `50` | Entity count to recommend `clear()` calls |

---

#### Join Optimization Analyzer

```yaml
doctrine_doctor:
    analyzers:
        join_optimization:
            enabled: true
            max_joins_recommended: 5
            max_joins_critical: 8
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `max_joins_recommended` | integer | `5` | Recommended maximum JOINs |
| `max_joins_critical` | integer | `8` | Critical threshold |

---

#### Partial Object Analyzer

```yaml
doctrine_doctor:
    analyzers:
        partial_object:
            enabled: true
            threshold: 5
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `5` | Minimum fields loaded to suggest partial objects |

---

#### Find All Analyzer

```yaml
doctrine_doctor:
    analyzers:
        find_all:
            enabled: true
            threshold: 99
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `99` | Row count to flag `findAll()` usage |

---

#### Get Reference Analyzer

```yaml
doctrine_doctor:
    analyzers:
        get_reference:
            enabled: true
            threshold: 2
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `enabled` | boolean | `true` | Enable/disable analyzer |
| `threshold` | integer | `2` | Minimum `find()` calls to recommend `getReference()` |

---

### 5.2 Security Analyzers

All security analyzers use `enabled` parameter only (no thresholds):

```yaml
doctrine_doctor:
    analyzers:
        dql_injection:
            enabled: true
        sql_injection_in_raw_queries:
            enabled: true
        sensitive_data_exposure:
            enabled: true
        insecure_random:
            enabled: true
```

**Security Best Practice**: Keep all security analyzers enabled at all times.

---

### 5.3 Integrity Analyzers

Integrity analyzers typically have no configurable parameters beyond `enabled`:

```yaml
doctrine_doctor:
    analyzers:
        cascade_configuration:
            enabled: true
        cascade_all:
            enabled: true
        bidirectional_consistency:
            enabled: true
        orphan_removal_without_cascade_remove:
            enabled: true
        # ... (see full list in user-guide/analyzers)
```

---

### 5.4 Configuration Analyzers

```yaml
doctrine_doctor:
    analyzers:
        strict_mode:
            enabled: true
        charset:
            enabled: true
        inno_db_engine:
            enabled: true
        connection_pooling:
            enabled: true
        doctrine_cache:
            enabled: true
```

Note: Some configuration analyzers are active but currently do not expose dedicated `analyzers.<key>` toggles in the configuration tree.

---

### 5.5 Integrity / Best-Practices Analyzers

```yaml
doctrine_doctor:
    analyzers:
        naming_convention:
            enabled: true
        collection_initialization:
            enabled: true
        missing_embeddable_opportunity:
            enabled: true
        blameable_trait:
            enabled: true
```

---

## 7. Performance Thresholds

### 7.1 Recommended Thresholds by Environment

#### Local Development

```yaml
doctrine_doctor:
    analyzers:
        slow_query:
            threshold: 10  # Fast local database
        n_plus_one:
            threshold: 2   # Strict detection
        missing_index:
            min_rows_scanned: 500  # Detect early
```

#### Shared Development Server

```yaml
doctrine_doctor:
    analyzers:
        slow_query:
            threshold: 50
        n_plus_one:
            threshold: 3
        missing_index:
            min_rows_scanned: 1000
```

#### Staging (Production-like)

```yaml
doctrine_doctor:
    analyzers:
        slow_query:
            threshold: 100
        n_plus_one:
            threshold: 5  # Reduce noise
        missing_index:
            min_rows_scanned: 5000  # Production-scale data
```

---

## 8. Group Management

> **⚠️ Note**: Group-based configuration (`groups:` node) is not yet implemented.
>
> To enable/disable specific analyzers, use individual analyzer configuration:
>
> ```yaml
> doctrine_doctor:
>     analyzers:
>         n_plus_one:
>             enabled: false  # Disable specific analyzer
>         slow_query:
>             enabled: true   # Keep enabled
> ```
>
> This feature is planned for a future release to allow bulk enable/disable by category.

---

## 9. Environment-Specific Configuration

### 9.1 Development Configuration

```yaml
# config/packages/dev/doctrine_doctor.yaml
doctrine_doctor:
    enabled: true

    profiler:
        show_in_toolbar: true
        show_debug_info: true  # Show analyzer performance metrics

    analyzers:
        n_plus_one:
            threshold: 2  # Strict

        slow_query:
            threshold: 20  # Fast local DB

        missing_index:
            explain_queries: true
```

### 9.2 Test Configuration

```yaml
# config/packages/test/doctrine_doctor.yaml
doctrine_doctor:
    enabled: false  # Disable to avoid test overhead
```

### 9.3 Production Configuration

```yaml
# config/packages/prod/doctrine_doctor.yaml
doctrine_doctor:
    enabled: false  # MUST be disabled in production
```

**Critical**: Doctrine Doctor should NEVER run in production. The bundle is excluded from production via:

- `composer require --dev`
- Explicit `enabled: false` in prod configuration

---

## 10. Advanced Configuration

### 10.1 Custom Analyzer Registration

```yaml
# config/services.yaml
services:
    App\Analyzer\CustomBusinessRuleAnalyzer:
        arguments:
            $threshold: 50
            $templateRenderer: '@AhmedBhs\DoctrineDoctor\Template\Renderer\TemplateRendererInterface'
        tags:
            - { name: 'doctrine_doctor.analyzer' }
```

### 10.2 Custom Template Renderer

```yaml
services:
    App\Infrastructure\MarkdownTemplateRenderer:
        arguments:
            $templateDirectory: '%kernel.project_dir%/templates/doctrine_doctor'

    # Override default renderer
    AhmedBhs\DoctrineDoctor\Template\Renderer\TemplateRendererInterface:
        alias: App\Infrastructure\MarkdownTemplateRenderer
```

### 10.3 Service Decoration

```yaml
services:
    App\Decorator\EnhancedIssueFactory:
        decorates: AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface
        arguments:
            $inner: '@.inner'
            $logger: '@logger'
```

### 10.4 Conditional Configuration via Environment Variables

```yaml
# config/packages/doctrine_doctor.yaml
doctrine_doctor:
    enabled: '%env(bool:DOCTRINE_DOCTOR_ENABLED)%'

    analyzers:
        slow_query:
            threshold: '%env(int:SLOW_QUERY_THRESHOLD)%'
```

```.env
# .env.local
DOCTRINE_DOCTOR_ENABLED=true
SLOW_QUERY_THRESHOLD=30
```

---

## Configuration Validation

### Validate Configuration Syntax

```bash
# Check YAML syntax
php bin/console lint:yaml config/packages/doctrine_doctor.yaml

# Validate container configuration
php bin/console debug:config doctrine_doctor

# Dump complete merged configuration
php bin/console debug:config doctrine_doctor --resolve-env
```

### Common Configuration Errors

#### 1. Invalid Threshold Type

```yaml
# 📢 Wrong
doctrine_doctor:
    analyzers:
        slow_query:
            threshold: "50"  # String instead of integer

# Correct
doctrine_doctor:
    analyzers:
        slow_query:
            threshold: 50
```

#### 2. Unknown Analyzer Name

```yaml
# 📢 Wrong (typo)
doctrine_doctor:
    analyzers:
        n_pluss_one:  # Typo
            enabled: true

# Correct
doctrine_doctor:
    analyzers:
        n_plus_one:
            enabled: true
```

#### 3. Missing Required Parameters

```yaml
# 📢 Incomplete
doctrine_doctor:
    analyzers:
        missing_index:
            enabled: true
            # Optional overrides omitted (defaults are used)

# Complete
doctrine_doctor:
    analyzers:
        missing_index:
            enabled: true
            slow_query_threshold: 50
            min_rows_scanned: 1000
            explain_queries: true
```

---

## Configuration Examples

### Minimal Configuration (Use Defaults)

```yaml
# config/packages/dev/doctrine_doctor.yaml
doctrine_doctor:
    enabled: true
```

### Performance-Focused Configuration

```yaml
doctrine_doctor:
    analyzers:
        n_plus_one:
            threshold: 2

        slow_query:
            threshold: 25

        missing_index:
            slow_query_threshold: 50
            min_rows_scanned: 500
```

### Security-Focused Configuration

```yaml
doctrine_doctor:
    # Enable only security analyzers individually
    analyzers:
        dql_injection:
            enabled: true
        sql_injection_in_raw_queries:
            enabled: true
        sensitive_data_exposure:
            enabled: true
        # Disable performance analyzers
        n_plus_one:
            enabled: false
        slow_query:
            enabled: false
```

### Full Customization

```yaml
doctrine_doctor:
    enabled: true

    profiler:
        show_in_toolbar: true
        show_debug_info: false

    analyzers:
        n_plus_one:
            enabled: true
            threshold: 5

        slow_query:
            enabled: true
            threshold: 100

        missing_index:
            enabled: true
            slow_query_threshold: 50
            min_rows_scanned: 1000
            explain_queries: true

        hydration:
            enabled: true
            row_threshold: 99
            critical_threshold: 999

        flush_in_loop:
            enabled: true
            flush_count_threshold: 5
            time_window_ms: 1000

        eager_loading:
            enabled: true
            join_threshold: 4
            critical_join_threshold: 7

        lazy_loading:
            enabled: true
            threshold: 10

        bulk_operation:
            enabled: true
            threshold: 20

        entity_manager_clear:
            enabled: true
            batch_size_threshold: 50

        join_optimization:
            enabled: true
            max_joins_recommended: 5
            max_joins_critical: 8

        partial_object:
            enabled: true
            threshold: 5

        find_all:
            enabled: true
            threshold: 99

        get_reference:
            enabled: true
            threshold: 2

        # Security (no thresholds)
        dql_injection:
            enabled: true
        sql_injection_in_raw_queries:
            enabled: true
        sensitive_data_exposure:
            enabled: true
        insecure_random:
            enabled: true

        # Integrity (no thresholds)
        cascade_configuration:
            enabled: true
        cascade_all:
            enabled: true
        bidirectional_consistency:
            enabled: true

        # Configuration (no thresholds)
        strict_mode:
            enabled: true
        charset:
            enabled: true
        inno_db_engine:
            enabled: true

        # Best Practices (no thresholds)
        naming_convention:
            enabled: true
        collection_initialization:
            enabled: true
        missing_embeddable_opportunity:
            enabled: true
        blameable_trait:
            enabled: true
```

---

## References

- [Symfony Configuration Reference](https://symfony.com/doc/current/configuration.html)
- [Symfony Best Practices - Configuration](https://symfony.com/doc/current/best_practices.html#configuration)
- [Environment Variables](https://symfony.com/doc/current/configuration.html#configuration-based-on-environment-variables)

---

**[← Back to Main Documentation]({{ site.baseurl }}/)** | **[Analyzer Reference →](../user-guide/analyzers)** | **[Architecture →](../advanced/architecture)**
