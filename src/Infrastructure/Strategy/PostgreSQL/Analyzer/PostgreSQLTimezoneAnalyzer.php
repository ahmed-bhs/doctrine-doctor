<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Infrastructure\Strategy\PostgreSQL\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Infrastructure\Strategy\Interface\TimezoneAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Issue\DatabaseConfigIssue;
use AhmedBhs\DoctrineDoctor\Utils\DatabasePlatformDetector;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * PostgreSQL-specific timezone analyzer.
 * Detects timezone mismatches and TIMESTAMP without timezone usage.
 */
final readonly class PostgreSQLTimezoneAnalyzer implements TimezoneAnalyzerInterface
{
    public function __construct(
        private Connection $connection,
        private SuggestionFactoryInterface $suggestionFactory,
        private DatabasePlatformDetector $databasePlatformDetector,
    ) {
    }

    public function analyze(): iterable
    {
        $pgTimezone  = $this->getPostgreSQLTimezone();
        $phpTimezone = $this->getPHPTimezone();

        // Issue 1: PostgreSQL timezone != PHP timezone
        if ($this->timezonesAreDifferent($pgTimezone, $phpTimezone)) {
            yield $this->createTimezoneMismatchIssue($pgTimezone, $phpTimezone);
        }

        // Issue 2: Using "localtime" timezone (ambiguous)
        if ('localtime' === strtolower($pgTimezone)) {
            yield $this->createLocaltimeWarningIssue();
        }

        // Issue 3: CRITICAL - Tables using TIMESTAMP without timezone
        $tablesWithoutTZ = $this->getTablesUsingTimestampWithoutTimezone();

        if ([] !== $tablesWithoutTZ) {
            yield $this->createTimestampWithoutTimezoneIssue($tablesWithoutTZ);
        }
    }

    private function getPostgreSQLTimezone(): string
    {
        $result = $this->connection->executeQuery('SHOW timezone');
        $row    = $this->databasePlatformDetector->fetchAssociative($result);

        return $row['timezone'] ?? $row['TimeZone'] ?? 'UTC';
    }

    private function getPHPTimezone(): string
    {
        return date_default_timezone_get();
    }

    private function timezonesAreDifferent(string $tz1, string $tz2): bool
    {
        $normalize = function (string $timezone): string {
            try {
                $dateTimeZone = new DateTimeZone($timezone);

                return $dateTimeZone->getName();
            } catch (\Exception $exception) {
                CaughtExceptions::record($exception);
                return $timezone;
            }
        };

        $normalized1 = $normalize($tz1);
        $normalized2 = $normalize($tz2);

        $utcEquivalents = ['UTC', 'GMT', 'Etc/UTC'];

        if (in_array($normalized1, $utcEquivalents, true) && in_array($normalized2, $utcEquivalents, true)) {
            return false;
        }

        return $normalized1 !== $normalized2;
    }

    private function createTimezoneMismatchIssue(string $pgTz, string $phpTz): DatabaseConfigIssue
    {
        return new DatabaseConfigIssue([
            'title'       => 'Timezone mismatch between PostgreSQL and PHP',
            'description' => sprintf(
                'PostgreSQL timezone is <code>%s</code> but PHP timezone is <code>%s</code>. ' .
                'NOW() and CURRENT_TIMESTAMP return a different time than PHP, so date filters and comparisons are off by the offset.',
                htmlspecialchars($pgTz, ENT_NOQUOTES),
                htmlspecialchars($phpTz, ENT_NOQUOTES),
            ),
            'severity'   => 'critical',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'Timezone configuration',
                    'current_value' => sprintf('PostgreSQL: %s, PHP: %s', $pgTz, $phpTz),
                    'recommended_value' => 'Both use UTC',
                    'description' => 'Synchronize PostgreSQL and PHP timezones',
                    'fix_command' => $this->getTimezoneFixCommand($phpTz),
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

    private function createLocaltimeWarningIssue(): DatabaseConfigIssue
    {
        return new DatabaseConfigIssue([
            'title'       => 'PostgreSQL using "localtime" timezone',
            'description' => 'PostgreSQL uses the "localtime" timezone, which follows the server system timezone. ' .
                'Stored dates shift if the server timezone changes.',
            'severity'   => 'warning',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'PostgreSQL timezone',
                    'current_value' => 'localtime',
                    'recommended_value' => 'UTC',
                    'description' => 'Set explicit timezone',
                    'fix_command' => $this->getTimezoneFixCommand('UTC'),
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

    /**
     * @return array<mixed>
     */
    private function getTablesUsingTimestampWithoutTimezone(): array
    {
        $sql = <<<SQL
                SELECT table_name, column_name, data_type
                FROM information_schema.columns
                WHERE table_schema = 'public'
                  AND data_type = 'timestamp without time zone'
                ORDER BY table_name, column_name
            SQL;

        $result = $this->connection->executeQuery($sql);

        return $this->databasePlatformDetector->fetchAllAssociative($result);
    }

    /**
     * @param array<mixed> $tables
     */
    private function createTimestampWithoutTimezoneIssue(array $tables): DatabaseConfigIssue
    {
        $tableList         = array_slice($tables, 0, 5);
        $tableDescriptions = array_map(
            fn (array $table): string => DescriptionHighlighter::code($table['table_name'] . '.' . $table['column_name']),
            $tableList,
        );
        $tableStr = implode(', ', $tableDescriptions);

        if (count($tables) > 5) {
            $tableStr .= sprintf(' (and %d more)', count($tables) - 5);
        }

        $fixCommands = [];

        foreach (array_slice($tables, 0, 5) as $table) {
            $fixCommands[] = sprintf(
                "-- Convert %s.%s to TIMESTAMPTZ\nALTER TABLE %s ALTER COLUMN %s TYPE timestamp with time zone;",
                $table['table_name'],
                $table['column_name'],
                $table['table_name'],
                $table['column_name'],
            );
        }

        return new DatabaseConfigIssue([
            'title'       => sprintf('%d columns using TIMESTAMP without timezone', count($tables)),
            'description' => sprintf(
                '%d columns use "timestamp without time zone": %s. ' .
                'Values are stored without an offset, so they shift with daylight saving changes or a server timezone change.',
                count($tables),
                $tableStr,
            ),
            'severity'   => 'critical',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'TIMESTAMP columns',
                    'current_value' => 'timestamp without time zone',
                    'recommended_value' => 'timestamp with time zone (TIMESTAMPTZ)',
                    'description' => 'Convert to TIMESTAMPTZ for proper timezone handling',
                    'fix_command' => implode("\n\n", $fixCommands) . "\n\n-- In Doctrine, use:\n#[Column(type: 'datetimetz')]",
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

    private function getTimezoneFixCommand(string $timezone): string
    {
        return <<<SQL
            -- Option 1: In postgresql.conf (recommended)
            timezone = '{$timezone}'
            # Then restart PostgreSQL

            -- Option 2: Set for specific database
            ALTER DATABASE your_db SET timezone = '{$timezone}';

            -- Option 3: Set in session (temporary)
            SET TIME ZONE '{$timezone}';

            -- Option 4: In Doctrine DBAL configuration
            doctrine:
                dbal:
                    options:
                        timezone: '{$timezone}'
            SQL;
    }
}
