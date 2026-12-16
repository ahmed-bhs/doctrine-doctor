<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Infrastructure\Strategy\MySQL\Analyzer;

use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Infrastructure\Strategy\Interface\CharsetAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Issue\DatabaseConfigIssue;
use AhmedBhs\DoctrineDoctor\Utils\DatabasePlatformDetector;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;

/**
 * MySQL-specific charset analyzer.
 * Detects issues with utf8 vs utf8mb4 charset configuration.
 */
final readonly class MySQLCharsetAnalyzer implements CharsetAnalyzerInterface
{
    private const string RECOMMENDED_CHARSET = 'utf8mb4';

    /**
     * System/framework tables that can be ignored for charset issues.
     */
    private const array SYSTEM_TABLES = [
        'doctrine_migration_versions',
        'migration_versions',
        'migrations',
        'phinxlog',
        'sessions',
        'cache',
        'cache_items',
        'messenger_messages',
    ];

    public function __construct(
        private Connection $connection,
        private SuggestionFactoryInterface $suggestionFactory,
        private DatabasePlatformDetector $databasePlatformDetector,
    ) {
    }

    public function analyze(): iterable
    {
        $databaseName = $this->connection->getDatabase();

        if (null === $databaseName) {
            return;
        }

        $dbCharset         = $this->getDatabaseCharset($databaseName);
        $problematicTables = $this->getTablesWithWrongCharset();

        // Check database charset
        if ('utf8' === $dbCharset || 'utf8mb3' === $dbCharset) {
            yield new DatabaseConfigIssue([
                'title'       => 'Database using utf8 instead of utf8mb4',
                'description' => sprintf(
                    'Database <code>%s</code> uses charset <code>%s</code>, which stores at most 3 bytes per character. ' .
                    'Emoji, some Asian characters and mathematical symbols are rejected or truncated on insert.',
                    htmlspecialchars($databaseName, ENT_NOQUOTES),
                    htmlspecialchars($dbCharset, ENT_NOQUOTES),
                ),
                'severity' => Severity::warning(),
                'suggestion' => $this->suggestionFactory->createFromTemplate(
                    templateName: 'Configuration/configuration',
                    context: [
                        'setting' => 'Database charset',
                        'current_value' => $dbCharset,
                        'recommended_value' => self::RECOMMENDED_CHARSET,
                        'description' => 'utf8mb4 supports all Unicode characters including emojis',
                        'fix_command' => sprintf('ALTER DATABASE `%s` CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci;', $databaseName),
                    ],
                    suggestionMetadata: new SuggestionMetadata(
                        type: SuggestionType::configuration(),
                        severity: Severity::info(),
                        title: 'Configuration Issue',
                        tags: ['configuration', 'settings'],
                    ),
                ),
                'backtrace' => null,
                'queries'   => [],
            ]);
        }

        // Check tables charset
        if ([] !== $problematicTables) {
            $tableList = implode(', ', array_map(static fn (mixed $table): string => DescriptionHighlighter::code((string) $table), array_slice($problematicTables, 0, 5)));

            if (count($problematicTables) > 5) {
                $tableList .= sprintf(' (and %d more)', count($problematicTables) - 5);
            }

            yield new DatabaseConfigIssue([
                'title'       => sprintf('%d tables using utf8 charset', count($problematicTables)),
                'description' => sprintf(
                    '%d tables use the utf8/utf8mb3 charset: %s. ' .
                    'Characters that need 4 bytes, such as emoji, are rejected or truncated on insert.',
                    count($problematicTables),
                    $tableList,
                ),
                'severity'   => count($problematicTables) > 10 ? Severity::critical() : Severity::warning(),
                'suggestion' => $this->suggestionFactory->createFromTemplate(
                    templateName: 'Configuration/configuration',
                    context: [
                        'setting' => 'Table charset',
                        'current_value' => 'utf8/utf8mb3',
                        'recommended_value' => self::RECOMMENDED_CHARSET,
                        'description' => 'Convert all tables to utf8mb4',
                        'fix_command' => $this->getTableConversionCommand($problematicTables),
                    ],
                    suggestionMetadata: new SuggestionMetadata(
                        type: SuggestionType::configuration(),
                        severity: Severity::info(),
                        title: 'Configuration Issue',
                        tags: ['configuration', 'settings'],
                    ),
                ),
                'backtrace' => null,
                'queries'   => [],
            ]);
        }
    }

    private function getDatabaseCharset(string $databaseName): string
    {
        $result = $this->connection->executeQuery(
            'SELECT DEFAULT_CHARACTER_SET_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$databaseName],
        );

        $row = $this->databasePlatformDetector->fetchAssociative($result);

        return $row['DEFAULT_CHARACTER_SET_NAME'] ?? 'unknown';
    }

    /**
     * @return array<string>
     */
    private function getTablesWithWrongCharset(): array
    {
        $databaseName = $this->connection->getDatabase();
        $result       = $this->connection->executeQuery(
            "SELECT TABLE_NAME, TABLE_COLLATION
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             AND (TABLE_COLLATION LIKE 'utf8_%' OR TABLE_COLLATION LIKE 'utf8mb3_%')
             AND TABLE_COLLATION NOT LIKE 'utf8mb4_%'",
            [$databaseName],
        );

        $tables = $this->databasePlatformDetector->fetchAllAssociative($result);
        $tableNames = array_column($tables, 'TABLE_NAME');

        // Filter out system tables
        return array_filter($tableNames, fn (string $tableName): bool => array_all(self::SYSTEM_TABLES, fn ($systemTable) => !str_contains(strtolower($tableName), strtolower((string) $systemTable))));
    }

    /**
     * @param array<string> $tables
     */
    private function getTableConversionCommand(array $tables): string
    {
        $commands = [];

        foreach (array_slice($tables, 0, 10) as $table) {
            $commands[] = sprintf('ALTER TABLE `%s` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;', $table);
        }

        if (count($tables) > 10) {
            $commands[] = '-- ... and ' . (count($tables) - 10) . ' more tables';
        }

        return implode("\n", $commands);
    }
}
