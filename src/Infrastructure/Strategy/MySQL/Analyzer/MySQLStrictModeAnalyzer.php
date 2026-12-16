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
use AhmedBhs\DoctrineDoctor\Infrastructure\Strategy\Interface\StrictModeAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Issue\DatabaseConfigIssue;
use AhmedBhs\DoctrineDoctor\Utils\DatabasePlatformDetector;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;

/**
 * MySQL-specific strict mode analyzer.
 * Detects missing SQL modes that ensure data integrity.
 */
final readonly class MySQLStrictModeAnalyzer implements StrictModeAnalyzerInterface
{
    private const array RECOMMENDED_SQL_MODES = [
        'STRICT_TRANS_TABLES',
        'NO_ZERO_DATE',
        'NO_ZERO_IN_DATE',
        'ERROR_FOR_DIVISION_BY_ZERO',
        'NO_ENGINE_SUBSTITUTION',
    ];

    public function __construct(
        private Connection $connection,
        private SuggestionFactoryInterface $suggestionFactory,
        private DatabasePlatformDetector $databasePlatformDetector,
    ) {
    }

    public function analyze(): iterable
    {
        $sqlMode      = $this->getSqlMode();
        $missingModes = $this->getMissingModes($sqlMode);

        if ([] !== $missingModes) {
            yield new DatabaseConfigIssue([
                'title'       => 'Missing SQL Strict Mode Settings',
                'description' => sprintf(
                    'sql_mode is missing %s. ' .
                    'Without them, MySQL silently truncates values and accepts invalid data instead of raising an error.',
                    implode(', ', array_map(DescriptionHighlighter::code(...), $missingModes)),
                ),
                'severity'   => count($missingModes) >= 3 ? Severity::critical() : Severity::warning(),
                'suggestion' => $this->suggestionFactory->createFromTemplate(
                    templateName: 'Configuration/configuration',
                    context: [
                        'setting' => 'sql_mode',
                        'current_value' => $sqlMode,
                        'recommended_value' => implode(',', self::RECOMMENDED_SQL_MODES),
                        'description' => 'Add missing modes to prevent data corruption and ensure data integrity',
                        'fix_command' => $this->getFixCommand($sqlMode, $missingModes),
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

    private function getSqlMode(): string
    {
        $result = $this->connection->executeQuery("SHOW VARIABLES LIKE 'sql_mode'");
        $row    = $this->databasePlatformDetector->fetchAssociative($result);

        return $row['Value'] ?? '';
    }

    /**
     * @return array<string>
     */
    private function getMissingModes(string $currentMode): array
    {
        $activeModes = array_map(trim(...), explode(',', strtoupper($currentMode)));
        $missing     = [];

        foreach (self::RECOMMENDED_SQL_MODES as $mode) {
            if (!in_array($mode, $activeModes, true)) {
                $missing[] = $mode;
            }
        }

        return $missing;
    }

    /**
     * @param array<string> $missingModes
     */
    private function getFixCommand(string $currentMode, array $missingModes): string
    {
        $allModes = array_merge(
            array_filter(array_map(trim(...), explode(',', $currentMode)), fn (string $mode): bool => '' !== $mode),
            $missingModes,
        );
        $newMode = implode(',', array_unique($allModes));

        return "-- In your MySQL configuration file (my.cnf or my.ini):\n" .
               "[mysqld]\n" .
               "sql_mode = '{$newMode}'\n\n" .
               "-- Or set it dynamically (session only):\n" .
               "SET SESSION sql_mode = '{$newMode}';\n\n" .
               "-- Or globally (requires SUPER privilege):\n" .
               sprintf("SET GLOBAL sql_mode = '%s';", $newMode);
    }
}
