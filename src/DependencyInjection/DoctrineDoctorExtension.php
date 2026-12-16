<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\DependencyInjection;

use AhmedBhs\DoctrineDoctor\Collector\AnalysisTiming;
use AhmedBhs\DoctrineDoctor\Collector\DoctrineDoctorDataCollector;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Webmozart\Assert\Assert;

class DoctrineDoctorExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        $configs = $this->resolveEnabledInConfigs(
            $container->getExtensionConfig($this->getAlias()),
            $container,
            envPlaceholderAsEnabled: true,
        );
        $config  = $this->processConfiguration(new Configuration(), $configs);

        if (!$config['enabled']) {
            return;
        }

        if ($container->hasExtension('twig')) {
            $container->prependExtensionConfig('twig', [
                'paths' => [
                    // Where the bundle is, not where Composer would put it: it may be loaded from another directory.
                    \dirname(__DIR__, 2) . '/templates' => 'doctrine_doctor',
                ],
            ]);
        }
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $configs       = $this->resolveEnabledInConfigs($configs, $container);
        $config        = $this->processConfiguration($configuration, $configs);

        if (!$config['enabled']) {
            return;
        }

        $this->registerGlobalParameters($container, $config);
        $this->registerAnalyzerParameters($container, $config);

        $yamlFileLoader = new YamlFileLoader(
            $container,
            new FileLocator(__DIR__ . '/../../config'),
        );
        $yamlFileLoader->load('services.yaml');

        if (interface_exists(\Doctrine\ORM\EntityManagerInterface::class)) {
            $yamlFileLoader->load('services_orm.yaml');
        }

        $this->disableAnalyzers($container, $config);

        $container->getDefinition(DoctrineDoctorDataCollector::class)
            ->setArgument('$analysisTiming', AnalysisTiming::from($config['profiler']['analysis_timing']))
            // A bool, or an env placeholder resolved per request (services stay registered)
            ->setArgument('$enabled', $config['enabled']);

        if (isset($config['profiler']['show_in_toolbar']) && !$config['profiler']['show_in_toolbar']) {
            $container->getDefinition(DoctrineDoctorDataCollector::class)
                ->clearTag('data_collector');
        }
    }

    #[\Override]
    public function getAlias(): string
    {
        return 'doctrine_doctor';
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerGlobalParameters(ContainerBuilder $containerBuilder, array $config): void
    {
        $containerBuilder->setParameter('doctrine_doctor.enabled', $config['enabled']);
        $containerBuilder->setParameter('doctrine_doctor.locale', $config['locale']);
        $containerBuilder->setParameter('doctrine_doctor.activation_cookie', $config['activation_cookie']);
        $containerBuilder->setParameter('doctrine_doctor.profiler.show_debug_info', $config['profiler']['show_debug_info']);
        $containerBuilder->setParameter('doctrine_doctor.analysis.exclude_third_party_entities', $config['analysis']['exclude_third_party_entities']);
        $containerBuilder->setParameter('doctrine_doctor.analysis.exclude_paths', $config['analysis']['exclude_paths']);
        $containerBuilder->setParameter('doctrine_doctor.analysis.source_dirs', $config['analysis']['source_dirs']);

        $containerBuilder->setParameter('doctrine_doctor.debug.enabled', $config['debug']['enabled'] ?? false);
        $containerBuilder->setParameter('doctrine_doctor.debug.internal_logging', $config['debug']['internal_logging'] ?? false);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerAnalyzerParameters(ContainerBuilder $containerBuilder, array $config): void
    {
        $analyzers = $config['analyzers'];
        $containerBuilder->setParameter('doctrine_doctor.analyzers.entity_manager_in_service.excluded_namespaces', $analyzers['entity_manager_in_service']['excluded_namespaces']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.collection_filtered_in_php.methods', $analyzers['collection_filtered_in_php']['methods']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.n_plus_one.threshold', $analyzers['n_plus_one']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.slow_query.threshold', $analyzers['slow_query']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.hydration.row_threshold', $analyzers['hydration']['row_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.hydration.critical_threshold', $analyzers['hydration']['critical_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.eager_loading.join_threshold', $analyzers['eager_loading']['join_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.eager_loading.critical_join_threshold', $analyzers['eager_loading']['critical_join_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.lazy_loading.threshold', $analyzers['lazy_loading']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.bulk_insert.threshold', $analyzers['bulk_insert']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.large_in_list.threshold', $analyzers['large_in_list']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.large_in_list.critical_threshold', $analyzers['large_in_list']['critical_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.collection_delete_reinsert.min_reinserted_rows', $analyzers['collection_delete_reinsert']['min_reinserted_rows']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.bulk_operation.threshold', $analyzers['bulk_operation']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.partial_object.threshold', $analyzers['partial_object']['threshold']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.missing_index.slow_query_threshold', $analyzers['missing_index']['slow_query_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.missing_index.min_rows_scanned', $analyzers['missing_index']['min_rows_scanned']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.missing_index.explain_queries', $analyzers['missing_index']['explain_queries']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.missing_index.inefficient_index_max_filtered_percent', $analyzers['missing_index']['inefficient_index_max_filtered_percent']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.find_all.threshold', $analyzers['find_all']['threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.get_reference.threshold', $analyzers['get_reference']['threshold']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.entity_manager_clear.batch_size_threshold', $analyzers['entity_manager_clear']['batch_size_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.flush_in_loop.flush_count_threshold', $analyzers['flush_in_loop']['flush_count_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.flush_in_loop.time_window_ms', $analyzers['flush_in_loop']['time_window_ms']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.order_by_without_limit.min_execution_time_ms', $analyzers['order_by_without_limit']['min_execution_time_ms']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.deep_offset_pagination.offset_warning_threshold', $analyzers['deep_offset_pagination']['offset_warning_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.deep_offset_pagination.offset_critical_threshold', $analyzers['deep_offset_pagination']['offset_critical_threshold']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.function_on_predicate_column.min_execution_time_ms', $analyzers['function_on_predicate_column']['min_execution_time_ms']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.or_across_joined_tables.min_execution_time_ms', $analyzers['or_across_joined_tables']['min_execution_time_ms']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.or_across_joined_tables.critical_execution_time_ms', $analyzers['or_across_joined_tables']['critical_execution_time_ms']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.join_optimization.max_joins_recommended', $analyzers['join_optimization']['max_joins_recommended']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.join_optimization.max_joins_critical', $analyzers['join_optimization']['max_joins_critical']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.cartesian_product.n1_collection_threshold', $analyzers['cartesian_product']['n1_collection_threshold']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.nested_relationship_n1.threshold', $analyzers['nested_relationship_n1']['threshold']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.query_caching_opportunity.static_tables', $analyzers['query_caching_opportunity']['static_tables']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.query_caching_opportunity.frequency_threshold', $analyzers['query_caching_opportunity']['frequency_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.query_caching_opportunity.second_level_cache_threshold', $analyzers['query_caching_opportunity']['second_level_cache_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.query_caching_opportunity.second_level_cache_max_avg_ms', $analyzers['query_caching_opportunity']['second_level_cache_max_avg_ms']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.sensitive_data_exposure.sensitive_patterns', $analyzers['sensitive_data_exposure']['sensitive_patterns']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.float_for_money.money_field_patterns', $analyzers['float_for_money']['money_field_patterns']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.float_for_money.money_entity_patterns', $analyzers['float_for_money']['money_entity_patterns']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.cascade_persist_on_independent_entity.independent_entity_patterns', $analyzers['cascade_persist_on_independent_entity']['independent_entity_patterns']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.transaction_boundary.max_flush_per_transaction', $analyzers['transaction_boundary']['max_flush_per_transaction']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.transaction_boundary.max_transaction_duration', $analyzers['transaction_boundary']['max_transaction_duration']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.single_table_inheritance_sparse_table.sparse_threshold', $analyzers['single_table_inheritance_sparse_table']['sparse_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.single_table_inheritance_sparse_table.min_unused_columns', $analyzers['single_table_inheritance_sparse_table']['min_unused_columns']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.class_table_inheritance_thin_subclass.min_fields_threshold', $analyzers['class_table_inheritance_thin_subclass']['min_fields_threshold']);
        $containerBuilder->setParameter('doctrine_doctor.analyzers.class_table_inheritance_depth.max_depth', $analyzers['class_table_inheritance_depth']['max_depth']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.missing_embeddable_opportunity.min_entities', $analyzers['missing_embeddable_opportunity']['min_entities']);

        $containerBuilder->setParameter('doctrine_doctor.analyzers.column_type.excluded_fields', $analyzers['column_type']['excluded_fields']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function disableAnalyzers(ContainerBuilder $containerBuilder, array $config): void
    {
        $allAnalyzers = $containerBuilder->findTaggedServiceIds('doctrine_doctor.analyzer');

        foreach (array_keys($allAnalyzers) as $analyzerClass) {
            $configKey = $this->classNameToConfigKey($analyzerClass);

            if (isset($config['analyzers'][$configKey])
                && false === (bool) ($config['analyzers'][$configKey]['enabled'] ?? true)
                && $containerBuilder->hasDefinition($analyzerClass)) {
                $containerBuilder->removeDefinition($analyzerClass);
            }
        }
    }

    /**
     * Converts an analyzer class name to its configuration key.
     * Uses naming convention: PascalCase → snake_case.
     *
     * Examples:
     *   NPlusOneAnalyzer → n_plus_one
     *   MissingIndexAnalyzer → missing_index
     *   SQLInjectionInRawQueriesAnalyzer → sql_injection_in_raw_queries
     *   DTOHydrationAnalyzer → dto_hydration
     */
    private function classNameToConfigKey(string $className): string
    {
        $lastBackslashPos = strrpos($className, '\\');
        $shortName = false !== $lastBackslashPos
            ? substr($className, $lastBackslashPos + 1)
            : $className;

        // Execution-mode split services (for example SQLInjectionInRawQueriesSourceAnalyzer)
        // share the configuration switch of their base analyzer.
        $withoutSuffix = (string) preg_replace('/(?:Source)?Analyzer$/', '', $shortName);
        Assert::stringNotEmpty($withoutSuffix, 'Class name must not be empty after removing Analyzer suffix');

        $step1 = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $withoutSuffix);

        $step2 = (string) preg_replace('/([a-z\d])([A-Z])/', '$1_$2', $step1);

        return strtolower($step2);
    }

    /**
     * Resolve and normalize only the root "enabled" key before strict boolean validation.
     *
     * @param array<array<string, mixed>> $configs
     *
     * @return array<array<string, mixed>>
     */
    private function resolveEnabledInConfigs(array $configs, ContainerBuilder $container, bool $envPlaceholderAsEnabled = false): array
    {
        foreach ($configs as $index => $config) {
            if (!\is_array($config) || !\array_key_exists('enabled', $config)) {
                continue;
            }

            // prepend() runs before env placeholders are accepted by the config tree:
            // a runtime switch may be on, so the bundle has to be prepared for it
            if ($envPlaceholderAsEnabled && $this->isEnvPlaceholder($config['enabled'], $container)) {
                $configs[$index]['enabled'] = true;

                continue;
            }

            $resolved = $container->getParameterBag()->resolveValue($config['enabled']);

            if (\is_string($resolved)) {
                $parsed = filter_var(trim($resolved), \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);
                if (null !== $parsed) {
                    $resolved = $parsed;
                }
            }

            $configs[$index]['enabled'] = $resolved;
        }

        return $configs;
    }

    private function isEnvPlaceholder(mixed $value, ContainerBuilder $container): bool
    {
        if (!\is_string($value)) {
            return false;
        }

        // Format placeholders back to "%env(...)%" without reading the env var
        $formatted = $container->resolveEnvPlaceholders($container->getParameterBag()->resolveValue($value), '%%env(%s)%%');

        return \is_string($formatted) && str_contains($formatted, '%env(');
    }
}
