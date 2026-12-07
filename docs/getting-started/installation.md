---
layout: default
title: Installation
parent: Getting Started
nav_order: 2
---

# Installation

Detailed installation guide for Doctrine Doctor.

---

## Requirements

- **PHP**: 8.4 or higher
- **Symfony**: 6.x, 7.x, or 8.x
- **Doctrine ORM**: 3.x or 4.x

---

## Install via Composer

```bash
composer require --dev ahmed-bhs/doctrine-doctor
```

{: .warning }
> **Development Only**: Always install Doctrine Doctor as a development dependency (`--dev`). Never use it in production.

---

## Symfony Flex Auto-Configuration

With Symfony Flex, the recipe registers the bundle in `config/bundles.php` for the `dev` and `test`
environments. That is all it does: **no configuration file is needed**, every option has a default value.

{: .note }
> Doctrine Doctor's recipe lives in `symfony/recipes-contrib`. Flex asks before running a contrib recipe:
> answer **yes** (or set `"allow-contrib": true` under `extra.symfony` in `composer.json`).
> With `--no-interaction` and contrib recipes disabled, the recipe is skipped: register the bundle by hand (below).

To change an option, create `config/packages/doctrine_doctor.yaml` and keep it under `when@dev` / `when@test`.
Every option and its default is listed in the [configuration reference](../configuration-reference.md), or in your project with:

```bash
php bin/console config:dump-reference doctrine_doctor
```

---

## Manual Configuration (Without Flex)

If you're not using Symfony Flex, register the bundle manually:

```php
<?php
// config/bundles.php

return [
    // ...
    AhmedBhs\DoctrineDoctor\DoctrineDoctorBundle::class => ['dev' => true, 'test' => true],
];
```

No configuration file is required: the bundle works with its defaults.

---

## Verify Installation

Check that the bundle is loaded:

```bash
php bin/console debug:container --parameter=kernel.bundles
```

You should see `DoctrineDoctorBundle` in the list.

---

## Enable Backtraces (Optional but Recommended)

To see code location backtraces in issue reports:

```yaml
# config/packages/dev/doctrine.yaml
doctrine:
    dbal:
        profiling_collect_backtrace: true
```

---

## Troubleshooting

### Bundle Not Showing in Profiler

1. **Check environment**: Ensure you're in `dev` environment
2. **Clear cache**: Run `php bin/console cache:clear`
3. **Check bundle registration**: Verify bundle is in `config/bundles.php` with `['dev' => true]`

### No Issues Detected

1. **Execute queries**: Make sure your page executes database queries
2. **Check configuration**: Verify `doctrine_doctor.enabled` is `true`
3. **Review thresholds**: Some analyzers might have high thresholds

### Permission Issues

If using the Missing Index Analyzer, ensure your database user has `SELECT` permissions to execute `EXPLAIN` queries.

---

## Next Steps

- [Quick Start Guide](quick-start)
- [First Steps](first-steps)
- [Configuration Reference]({{ site.baseurl }}/user-guide/configuration)
