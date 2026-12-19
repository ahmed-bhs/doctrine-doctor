<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor;

use AhmedBhs\DoctrineDoctor\Analyzer\AnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Analyzer\StaticAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collector\AnalysisResultStore;
use AhmedBhs\DoctrineDoctor\DependencyInjection\Compiler\AnalyzerExecutionModePass;
use AhmedBhs\DoctrineDoctor\DependencyInjection\Compiler\ConditionalLoggerPass;
use AhmedBhs\DoctrineDoctor\DependencyInjection\Compiler\RemoveOrmServicesPass;
use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlParserCache;
use AhmedBhs\DoctrineDoctor\Translation\Translator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use function dirname;

/**
 * Doctrine Doctor Bundle - Runtime Analysis Tool for Doctrine ORM.
 * This development bundle integrates into the Symfony Web Profiler to provide
 * real-time analysis of Doctrine ORM usage during development. Unlike static
 * analysis tools (PHPStan, Psalm), it analyzes actual query execution at runtime
 * to detect:
 * - Performance bottlenecks (N+1 queries, missing indexes, slow queries)
 * - Security vulnerabilities (DQL/SQL injection, sensitive data exposure)
 * - Best practice violations (cascade configs, type mismatches, naming conventions)
 * Analysis runs after the HTTP response has been sent (php-fpm), or when the
 * profile is opened in the toolbar/profiler, to avoid impacting request time.
 * Key Features:
 * - 68 specialized analyzers across 5 categories
 * - Zero runtime overhead (analysis runs post-response)
 * - Actionable suggestions with code examples
 * - Real execution context (actual data, parameters, EXPLAIN plans)
 * @see https://github.com/ahmed-bhs/doctrine-doctor
 */
class DoctrineDoctorBundle extends Bundle
{
    #[\Override]
    public function getPath(): string
    {
        return dirname(__DIR__);
    }

    #[\Override]
    public function boot(): void
    {
        if ($this->container?->hasParameter('doctrine_doctor.locale')) {
            $locale = $this->container->getParameter('doctrine_doctor.locale');
            Translator::setLocale(\is_string($locale) ? $locale : 'en');
        }

        if ($this->container?->hasParameter('kernel.cache_dir')) {
            $cacheDir = $this->container->getParameter('kernel.cache_dir');
            SqlParserCache::useDirectory(\is_string($cacheDir) ? $cacheDir . '/doctrine_doctor/sql' : null);
        }

        // Collectors loaded from the profiler storage have no services: give them
        // access to the results of deferred analyses (AnalysisTiming::OnView)
        if ($this->container?->has(AnalysisResultStore::class)) {
            $resultStore = $this->container->get(AnalysisResultStore::class);
            \assert($resultStore instanceof AnalysisResultStore);
            AnalysisResultStore::useAsDefault($resultStore);
        }
    }

    #[\Override]
    public function shutdown(): void
    {
        AnalysisResultStore::useAsDefault(null);
        SqlParserCache::useDirectory(null);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Register compiler pass to conditionally disable logging for performance
        // When debug.internal_logging is false (default), all loggers become NullLogger
        // This saves ~133ms overhead from Monolog calls
        $container->addCompilerPass(new ConditionalLoggerPass());
        $container->registerForAutoconfiguration(AnalyzerInterface::class)
            ->addTag('doctrine_doctor.runtime_analyzer');
        $container->registerForAutoconfiguration(StaticAnalyzerInterface::class)
            ->addTag('doctrine_doctor.static_analyzer');
        $container->addCompilerPass(new AnalyzerExecutionModePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new RemoveOrmServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -100);
    }
}
