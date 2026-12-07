<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Doctrine\Set\DoctrineSetList;
use Rector\Symfony\Set\SymfonySetList;
use Rector\Set\ValueObject\LevelSetList;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Renaming\Rector\Name\RenameClassRector;
use Rector\Symfony\CodeQuality\Rector\Class_\EventSubscriberToAttributeRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        __DIR__ . '/tests/Fixtures',
        // Subscribers are registered with an explicit kernel.event_subscriber tag
        EventSubscriberToAttributeRector::class,
        // The DBAL 4 rename SqlitePlatform -> SQLitePlatform matches the new name too, class names being case-insensitive
        // listViews() is the fallback for DBAL versions without introspectViews()
        RenameMethodRector::class => [
            __DIR__ . '/src/Analyzer/Integrity/WritableEntityOnViewAnalyzer.php',
        ],
        RenameClassRector::class => [
            __DIR__ . '/src/Collector/Helper/DatabaseInfoCollector.php',
            __DIR__ . '/src/Utils/DatabasePlatformDetector.php',
            __DIR__ . '/tests/Unit/Analyzer/MissingIndexAnalyzerErrorLoggingTest.php',
        ],
    ])
    // GitHub runners are slower than the default 120s per parallel job
    ->withParallel(timeoutSeconds: 300)
    ->withSets([
        DoctrineSetList::COMPOSER_BASED,
        LevelSetList::UP_TO_PHP_84,
        SymfonySetList::COMPOSER_BASED,
    ]);
