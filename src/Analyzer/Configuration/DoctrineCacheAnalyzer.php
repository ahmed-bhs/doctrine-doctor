<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Configuration;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\MetadataAnalyzerTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\ConfigurationIssue;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\Cache\CacheConfiguration;
use Doctrine\ORM\Cache\CacheFactory;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Detects suboptimal Doctrine cache configuration.
 * Using ArrayCache in production is CATASTROPHIC for performance:
 * - Metadata cache: Reparses entity annotations on EVERY request (-50-80% perf)
 * - Query cache: Recompiles DQL queries on EVERY execution (-30-50% perf)
 * - Result cache: No caching of query results at all
 * This is one of the most common production mistakes and has
 * massive performance impact.
 * Example:
 * BAD (default):
 *   metadata_cache_driver: array  # Catastrophic in production!
 *  GOOD:
 *   metadata_cache_driver:
 *     type: pool
 *     pool: doctrine.system_cache_pool  # Redis/APCu
 */
class DoctrineCacheAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    /**
     * Cache implementation class names.
     */
    private const array ARRAY_CACHE_CLASSES = [
        'Doctrine\Common\Cache\ArrayCache',
        'Doctrine\Common\Cache\Cache',
        \Symfony\Component\Cache\Adapter\ArrayAdapter::class,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly string $environment = 'prod',
        private readonly ?string $projectDir = null,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () {
                $yamlIssues = $this->checkYamlConfiguration();
                foreach ($yamlIssues as $issue) {
                    yield $issue;
                }

                if ('prod' !== $this->environment) {
                    return;
                }

                $configuration = $this->entityManager->getConfiguration();
                $metadataIssue = $this->checkMetadataCache($configuration);

                if ($metadataIssue instanceof ConfigurationIssue) {
                    yield $metadataIssue;
                }

                $queryIssue = $this->checkQueryCache($configuration);

                if ($queryIssue instanceof ConfigurationIssue) {
                    yield $queryIssue;
                }

                $resultIssue = $this->checkResultCache($configuration);

                if ($resultIssue instanceof ConfigurationIssue) {
                    yield $resultIssue;
                }

                $proxyIssue = $this->checkProxyConfiguration($configuration);

                if ($proxyIssue instanceof ConfigurationIssue) {
                    yield $proxyIssue;
                }

                if ($configuration->isSecondLevelCacheEnabled()) {
                    $secondLevelIssue = $this->checkSecondLevelCache($configuration);

                    if ($secondLevelIssue instanceof ConfigurationIssue) {
                        yield $secondLevelIssue;
                    }
                }
            },
        );
    }

    public function getName(): string
    {
        return 'Doctrine Cache Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects suboptimal Doctrine cache configuration (ArrayCache in production causes 50-80% performance loss)';
    }

    /**
     * Check YAML configuration files for production cache issues.
     * This method analyzes config/packages/doctrine.yaml to detect issues
     * even when running in dev/test environments.
     *
     * @return array<ConfigurationIssue>
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function checkYamlConfiguration(): array
    {
        $issues = [];

        if (null === $this->projectDir || '' === $this->projectDir) {
            return $issues;
        }

        $configFile = $this->projectDir . '/config/packages/doctrine.yaml';

        if (!file_exists($configFile)) {
            return $issues;
        }

        try {
            $config = Yaml::parseFile($configFile);

            if (isset($config['when@prod']['doctrine']['orm'])) {
                $prodOrmConfig = $config['when@prod']['doctrine']['orm'];

                if (!isset($prodOrmConfig['metadata_cache_driver'])) {
                    $issues[] = $this->createYamlIssue(
                        'critical',
                        'Missing Metadata Cache in Production Config',
                        'Production configuration (when@prod) does not define metadata_cache_driver. ' .
                        'Doctrine reparses all entity metadata on every request in production.',
                        'metadata',
                        'not configured',
                        '-50 to -80%',
                        $configFile,
                    );
                } elseif (isset($prodOrmConfig['metadata_cache_driver']['type'])
                    && 'array' === $prodOrmConfig['metadata_cache_driver']['type']) {
                    $issues[] = $this->createYamlIssue(
                        'critical',
                        'Array Cache in Production Config (Metadata)',
                        'Production configuration (when@prod) uses array cache for metadata. ' .
                        'Entity metadata is reparsed on every request in production.',
                        'metadata',
                        'array (in when@prod)',
                        '-50 to -80%',
                        $configFile,
                    );
                }

                if (!isset($prodOrmConfig['query_cache_driver'])) {
                    $issues[] = $this->createYamlIssue(
                        'critical',
                        'Missing Query Cache in Production Config',
                        'Production configuration (when@prod) does not define query_cache_driver. ' .
                        'DQL queries are recompiled to SQL on every execution in production.',
                        'query',
                        'not configured',
                        '-30 to -50%',
                        $configFile,
                    );
                } elseif (isset($prodOrmConfig['query_cache_driver']['type'])
                    && 'array' === $prodOrmConfig['query_cache_driver']['type']) {
                    $issues[] = $this->createYamlIssue(
                        'critical',
                        'Array Cache in Production Config (Query)',
                        'Production configuration (when@prod) uses array cache for queries. ' .
                        'DQL queries are recompiled to SQL on every request in production.',
                        'query',
                        'array (in when@prod)',
                        '-30 to -50%',
                        $configFile,
                    );
                }

                if (!isset($prodOrmConfig['result_cache_driver'])) {
                    $issues[] = $this->createYamlIssue(
                        'warning',
                        'Missing Result Cache in Production Config',
                        'Production configuration (when@prod) does not define result_cache_driver. ' .
                        'Query results cannot be cached across requests in production.',
                        'result',
                        'not configured',
                        'Varies (0-50%)',
                        $configFile,
                    );
                } elseif (isset($prodOrmConfig['result_cache_driver']['type'])
                    && 'array' === $prodOrmConfig['result_cache_driver']['type']) {
                    $issues[] = $this->createYamlIssue(
                        'warning',
                        'Array Cache in Production Config (Result)',
                        'Production configuration (when@prod) uses array cache for results. ' .
                        'Query results cannot be cached across requests in production.',
                        'result',
                        'array (in when@prod)',
                        'Varies (0-50%)',
                        $configFile,
                    );
                }
            }
        } catch (\Exception $exception) {
            CaughtExceptions::record($exception);
            return $issues;
        }

        return $issues;
    }

    /**
     * Create a cache configuration issue from YAML analysis.
     */
    private function createYamlIssue(
        string $severity,
        string $title,
        string $message,
        string $cacheType,
        string $currentConfig,
        string $performanceImpact,
        string $configFile,
    ): ConfigurationIssue {
        $configurationIssue = new ConfigurationIssue([
            'cache_type'         => $cacheType,
            'current_config'     => $currentConfig,
            'performance_impact' => $performanceImpact,
            'config_file'        => $configFile,
        ]);

        $configurationIssue->setSeverity($severity);
        $configurationIssue->setTitle($title);
        $configurationIssue->setMessage(
            $message . ' Configuration file: ' . DescriptionHighlighter::code(basename($configFile)) . '.',
        );

        $cacheLabel = match ($cacheType) {
            'metadata' => 'Metadata Cache',
            'query' => 'Query Cache',
            'result' => 'Result Cache',
            'second_level' => 'Second Level Cache',
            default => 'Cache',
        };
        $isMissing = 'not configured' === $currentConfig;
        $templateName = $isMissing
            ? 'Configuration/missing_cache_production'
            : 'Configuration/array_cache_production';
        // The label is translated on its own: the title is then built from the translated format.
        $suggestionTitle = $isMissing
            ? sprintf('Missing Cache in Production (%s)', $cacheLabel)
            : sprintf('ArrayCache in Production (%s)', $cacheLabel);

        $suggestion = $this->suggestionFactory->createFromTemplate(
            templateName: $templateName,
            context: [
                'cache_type' => $cacheType,
                'current_config' => $currentConfig,
                'cache_label' => $cacheLabel,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::configuration(),
                severity: 'metadata' === $cacheType ? Severity::critical() : Severity::warning(),
                title: $suggestionTitle,
                tags: ['configuration', 'cache', 'performance'],
            ),
        );

        $configurationIssue->setSuggestion($suggestion);

        return $configurationIssue;
    }

    /**
     * Check metadata cache configuration.
     */
    private function checkMetadataCache(Configuration $configuration): ?ConfigurationIssue
    {
        $cache = $configuration->getMetadataCache();

        if (!$cache instanceof CacheItemPoolInterface) {
            return $this->createIssue(
                'critical',
                'No Metadata Cache Configured',
                'Metadata cache is not configured. Doctrine reparses all entity metadata on every request.',
                'metadata',
                'none',
                '-70 to -90%',
            );
        }

        if ($this->isArrayCache($cache)) {
            return $this->createIssue(
                'critical',
                'Array Cache in Production (Metadata)',
                'metadata_cache_driver is using ArrayCache, which lives for one request only. Entity metadata is reparsed on every request.',
                'metadata',
                'array',
                '-50 to -80%',
            );
        }

        if ($this->isFilesystemCache($cache)) {
            return $this->createIssue(
                'warning',
                'Filesystem Cache for Metadata (Suboptimal)',
                'metadata_cache_driver is using filesystem cache. Every metadata read goes to disk instead of shared memory.',
                'metadata',
                'filesystem',
                '-20 to -30%',
            );
        }

        return null;
    }

    /**
     * Check query cache configuration.
     */
    private function checkQueryCache(Configuration $configuration): ?ConfigurationIssue
    {
        $cache = $configuration->getQueryCache();

        if (!$cache instanceof CacheItemPoolInterface) {
            return $this->createIssue(
                'warning',
                'No Query Cache Configured',
                'Query cache is not configured. DQL queries are recompiled to SQL on every execution.',
                'query',
                'none',
                '-40 to -60%',
            );
        }

        if ($this->isArrayCache($cache)) {
            return $this->createIssue(
                'warning',
                'Array Cache in Production (Query)',
                'query_cache_driver is using ArrayCache, which lives for one request only. DQL queries are recompiled to SQL on every request.',
                'query',
                'array',
                '-30 to -50%',
            );
        }

        if ($this->isFilesystemCache($cache)) {
            return $this->createIssue(
                'warning',
                'Filesystem Cache for Queries (Suboptimal)',
                'query_cache_driver is using filesystem cache. Every compiled query is read from disk instead of shared memory.',
                'query',
                'filesystem',
                '-10 to -20%',
            );
        }

        return null;
    }

    /**
     * Check result cache configuration.
     */
    private function checkResultCache(Configuration $configuration): ?ConfigurationIssue
    {
        $cache = $configuration->getResultCache();

        if (!$cache instanceof CacheItemPoolInterface) {
            return $this->createIssue(
                'warning',
                'No Result Cache Configured',
                'Result cache is not configured. Queries that call enableResultCache() still hit the database every time.',
                'result',
                'none',
                'Varies (0-50% for cacheable queries)',
            );
        }

        if ($this->isArrayCache($cache)) {
            return $this->createIssue(
                'warning',
                'Array Cache for Results',
                'result_cache_driver is using ArrayCache, which lives for one request only. Cached results are lost between requests.',
                'result',
                'array',
                'Varies',
            );
        }

        return null;
    }

    /**
     * Check proxy auto-generation configuration.
     */
    private function checkProxyConfiguration(Configuration $configuration): ?ConfigurationIssue
    {
        // Native lazy objects (ORM 3.4+ on PHP 8.4) replace generated proxy classes:
        // the auto-generation setting is then ignored, and reading it is deprecated.
        if (method_exists($configuration, 'isNativeLazyObjectsEnabled') && $configuration->isNativeLazyObjectsEnabled()) {
            return null;
        }

        $autoGenerate = $configuration->getAutoGenerateProxyClasses();

        if (in_array($autoGenerate, [1, 2], true)) {
            $configurationIssue = new ConfigurationIssue([
                'cache_type'         => 'proxy',
                'current_config'     => 'auto_generate: true',
                'recommended_config' => 'auto_generate: false',
            ]);

            $configurationIssue->setSeverity('critical');
            $configurationIssue->setTitle('Proxy Auto-Generation Enabled in Production (runtime)');
            $configurationIssue->setMessage(
                'auto_generate_proxy_classes is enabled at runtime in production (value read from the EntityManager). ' .
                'Doctrine checks the filesystem for proxy classes on every request.',
            );

            $suggestion = $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/proxy_auto_generate',
                context: [],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::configuration(),
                    severity: Severity::critical(),
                    title: 'Proxy Auto-Generation Enabled in Production (runtime)',
                    tags: ['configuration', 'proxy', 'performance'],
                ),
            );

            $configurationIssue->setSuggestion($suggestion);

            return $configurationIssue;
        }

        return null;
    }

    /**
     * Check second level cache configuration.
     */
    private function checkSecondLevelCache(Configuration $configuration): ?ConfigurationIssue
    {
        $cacheConfig = $configuration->getSecondLevelCacheConfiguration();

        if (!$cacheConfig instanceof CacheConfiguration) {
            return null;
        }

        $cacheFactory = $cacheConfig->getCacheFactory();

        if (!$cacheFactory instanceof CacheFactory) {
            return null;
        }

        try {
            $reflectionClass  = new ReflectionClass($cacheFactory::class);
            $regionsCacheProp = $reflectionClass->getProperty('regionsConfiguration');
            $regionsCacheProp->getValue($cacheFactory);

            return $this->createIssue(
                'warning',
                'Second Level Cache Configuration',
                'Second level cache is enabled. Ensure it uses Redis/APCu and not ArrayCache.',
                'second_level',
                'unknown',
                'Varies',
            );
        } catch (\Exception $exception) {
            CaughtExceptions::record($exception);
            return null;
        }
    }

    /**
     * Check if cache is ArrayCache.
     */
    private function isArrayCache(CacheItemPoolInterface $cacheItemPool): bool
    {
        $className = $cacheItemPool::class;

        foreach (self::ARRAY_CACHE_CLASSES as $arrayClass) {
            if ($className === $arrayClass || is_subclass_of($className, $arrayClass)) {
                return true;
            }
        }

        return str_contains($className, 'ArrayAdapter');
    }

    /**
     * Check if cache is FilesystemCache.
     */
    private function isFilesystemCache(CacheItemPoolInterface $cacheItemPool): bool
    {
        $className = $cacheItemPool::class;

        return str_contains($className, 'FilesystemCache')
               || str_contains($className, 'FilesystemAdapter')
               || str_contains($className, 'PhpFilesAdapter');
    }

    /**
     * Create a cache configuration issue.
     */
    private function createIssue(
        string $severity,
        string $title,
        string $message,
        string $cacheType,
        string $currentConfig,
        string $performanceImpact,
    ): ConfigurationIssue {
        $configurationIssue = new ConfigurationIssue([
            'cache_type'         => $cacheType,
            'current_config'     => $currentConfig,
            'performance_impact' => $performanceImpact,
        ]);

        $configurationIssue->setSeverity($severity);
        $configurationIssue->setTitle($title);
        $configurationIssue->setMessage($message);

        $cacheLabel = match ($cacheType) {
            'metadata' => 'Metadata Cache',
            'query' => 'Query Cache',
            'result' => 'Result Cache',
            'second_level' => 'Second Level Cache',
            default => 'Cache',
        };
        $suggestion = $this->suggestionFactory->createFromTemplate(
            templateName: 'Configuration/array_cache_production',
            context: [
                'cache_type' => $cacheType,
                'current_config' => $currentConfig,
                'cache_label' => $cacheLabel,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::configuration(),
                severity: 'metadata' === $cacheType ? Severity::critical() : Severity::warning(),
                title: sprintf('ArrayCache in Production (%s)', $cacheLabel),
                tags: ['configuration', 'cache', 'performance'],
            ),
        );

        $configurationIssue->setSuggestion($suggestion);

        return $configurationIssue;
    }
}
