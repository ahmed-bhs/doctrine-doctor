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
use AhmedBhs\DoctrineDoctor\Analyzer\DatabaseAuditAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\DatabaseConfigIssue;
use AhmedBhs\DoctrineDoctor\Utils\DatabasePlatformDetector;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Analyzes table engine configuration.
 * Detects tables using MyISAM instead of InnoDB (no transactions, no foreign keys).
 * Platform compatibility:
 * - MySQL: Full support - checks for InnoDB vs MyISAM
 * - MariaDB: Full support - checks for InnoDB vs MyISAM/Aria
 * - PostgreSQL: ⏭️ Skipped (doesn't have storage engines)
 * - Doctrine DBAL: 2.x and 3.x+ compatible
 */
class InnoDBEngineAnalyzer implements DatabaseAuditAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    public function __construct(
        private readonly Connection $connection,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly ?DatabasePlatformDetector $databasePlatformDetector = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () {
                try {
                    $detector = $this->databasePlatformDetector ?? new DatabasePlatformDetector($this->connection);

                    // Skip if not MySQL/MariaDB (PostgreSQL doesn't have storage engines)
                    if (!$detector->isMySQLFamily()) {
                        return;
                    }

                    $nonInnoDBTables = $this->getNonInnoDBTables($detector);

                    if ([] !== $nonInnoDBTables) {
                        $tableList = implode(', ', array_slice(array_column($nonInnoDBTables, 'name'), 0, 5));
                        $tableChips = implode(', ', array_map(static fn (mixed $name): string => DescriptionHighlighter::code((string) $name), array_slice(array_column($nonInnoDBTables, 'name'), 0, 5)));

                        if (count($nonInnoDBTables) > 5) {
                            $tableList .= sprintf(' (and %d more)', count($nonInnoDBTables) - 5);
                            $tableChips .= sprintf(' (and %d more)', count($nonInnoDBTables) - 5);
                        }

                        $engineList = array_unique(array_column($nonInnoDBTables, 'engine'));
                        $engineChips = implode(', ', array_map(static fn (mixed $engine): string => DescriptionHighlighter::code((string) $engine), $engineList));

                        yield new DatabaseConfigIssue([
                            'title'       => 1 === count($nonInnoDBTables) ? sprintf('Table not using InnoDB: %s', $tableList) : sprintf('%d tables not using InnoDB engine', count($nonInnoDBTables)),
                            // One whole sentence per count, so the catalog can translate it.
                            'description' => (1 === count($nonInnoDBTables)
                                ? sprintf('1 table uses a non-InnoDB engine (%s): %s. ', $engineChips, $tableChips)
                                : sprintf('%d tables use a non-InnoDB engine (%s): %s. ', count($nonInnoDBTables), $engineChips, $tableChips))
                                . 'Engines such as MyISAM ignore transactions and foreign keys, so a rollback or a crash can leave partial data.',
                            'severity'   => count($nonInnoDBTables) > 5 ? 'critical' : 'warning',
                            'suggestion' => $this->suggestionFactory->createFromTemplate(
                                templateName: 'Configuration/configuration',
                                context: [
                                    'setting' => 'Table engine',
                                    'current_value' => implode(', ', $engineList),
                                    'recommended_value' => 'InnoDB',
                                    'description' => 'InnoDB provides ACID transactions, foreign keys, and better crash recovery',
                                    'fix_command' => $this->getConversionCommand($nonInnoDBTables),
                                ],
                                suggestionMetadata: new SuggestionMetadata(
                                    type: SuggestionType::configuration(),
                                    severity: Severity::info(),
                                    title: 'Configuration Issue: Table engine',
                                    tags: ['configuration', 'settings'],
                                ),
                            ),
                            'backtrace' => null,
                            'queries'   => [],
                        ]);
                    }
                } catch (\Throwable $throwable) {
                    $this->logger?->error('InnoDBEngineAnalyzer failed', [
                        'exception' => $throwable::class,
                        'message' => $throwable->getMessage(),
                        'file' => $throwable->getFile(),
                        'line' => $throwable->getLine(),
                    ]);
                }
            },
        );
    }

    private function getNonInnoDBTables(DatabasePlatformDetector $databasePlatformDetector): array
    {
        $databaseName = $this->connection->getDatabase();
        $result       = $this->connection->executeQuery(
            "SELECT TABLE_NAME, ENGINE
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             AND ENGINE != 'InnoDB'
             AND TABLE_TYPE = 'BASE TABLE'",
            [$databaseName],
        );

        // DBAL 2.x/3.x compatibility
        $tables = $databasePlatformDetector->fetchAllAssociative($result);

        return array_map(fn (array $row): array => [
            'name'   => $row['TABLE_NAME'],
            'engine' => $row['ENGINE'] ?? 'Unknown',
        ], $tables);
    }

    private function getConversionCommand(array $tables): string
    {
        $commands   = [];
        $commands[] = '-- WARNING: Converting to InnoDB may take time on large tables';
        $commands[] = "-- Backup your database before running these commands!
";

        foreach (array_slice($tables, 0, 10) as $table) {
            $commands[] = sprintf('ALTER TABLE `%s` ENGINE=InnoDB;', $table['name']);
        }

        if (count($tables) > 10) {
            $commands[] = "
-- ... and " . (count($tables) - 10) . ' more tables';
        }

        return implode("
", $commands);
    }
}
