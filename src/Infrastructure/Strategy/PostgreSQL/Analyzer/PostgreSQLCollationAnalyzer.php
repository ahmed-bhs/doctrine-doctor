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
use AhmedBhs\DoctrineDoctor\Infrastructure\Strategy\Interface\CollationAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Issue\DatabaseConfigIssue;
use AhmedBhs\DoctrineDoctor\Utils\DatabasePlatformDetector;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Connection;

/**
 * PostgreSQL-specific collation analyzer.
 * Detects issues with collation configuration ("C" vs locale-aware, ICU vs libc).
 */
final readonly class PostgreSQLCollationAnalyzer implements CollationAnalyzerInterface
{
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

        $dbCollation  = $this->getDatabaseCollation();
        $dbCtype      = $this->getDatabaseCtype();

        // Issue 1: Database using "C" collation (byte-order, not locale-aware)
        if ('C' === $dbCollation || 'POSIX' === $dbCollation) {
            yield $this->createByteOrderCollationIssue($databaseName, $dbCollation);
        }

        // Issue 2: Collation != Ctype (unusual and potentially problematic)
        if ($dbCollation !== $dbCtype) {
            yield $this->createCollationCtypeMismatchIssue($dbCollation, $dbCtype);
        }

        // Issue 3: Check for column-level collation mismatches in FK relationships
        $fkCollationMismatches = $this->getForeignKeyCollationMismatches();

        if ([] !== $fkCollationMismatches) {
            yield $this->createForeignKeyCollationIssue($fkCollationMismatches);
        }

        // Issue 4: Check if using ICU collations (available PostgreSQL 10+)
        $hasICUCollations = $this->hasICUCollationSupport();

        if ($hasICUCollations && !$this->isUsingICUCollations()) {
            yield $this->createICUCollationSuggestionIssue();
        }
    }

    private function getDatabaseCollation(): string
    {
        $sql    = 'SELECT datcollate FROM pg_database WHERE datname = current_database()';
        $result = $this->connection->executeQuery($sql);
        $row    = $this->databasePlatformDetector->fetchAssociative($result);

        return $row['datcollate'] ?? 'unknown';
    }

    private function getDatabaseCtype(): string
    {
        $sql    = 'SELECT datctype FROM pg_database WHERE datname = current_database()';
        $result = $this->connection->executeQuery($sql);
        $row    = $this->databasePlatformDetector->fetchAssociative($result);

        return $row['datctype'] ?? 'unknown';
    }

    private function createByteOrderCollationIssue(string $databaseName, string $collation): DatabaseConfigIssue
    {
        return new DatabaseConfigIssue([
            'title'       => sprintf('Database using "%s" collation (byte-order, not locale-aware)', $collation),
            'description' => sprintf(
                'Database <code>%s</code> uses <code>%s</code> collation, which sorts by byte value instead of linguistic rules. ' .
                'Non-ASCII characters sort in the wrong place (for example "ä" after "z").',
                htmlspecialchars($databaseName, ENT_NOQUOTES),
                htmlspecialchars($collation, ENT_NOQUOTES),
            ),
            'severity'   => 'warning',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'Database collation',
                    'current_value' => $collation,
                    'recommended_value' => 'en_US.UTF-8 (or your locale)',
                    'description' => 'Recreate database with locale-aware collation',
                    'fix_command' => sprintf(
                        "-- Collation cannot be changed after creation. Dump and recreate:\n\n" .
                    "pg_dump -U user %s > backup.sql\n" .
                    "DROP DATABASE %s;\n" .
                    "CREATE DATABASE %s ENCODING 'UTF8' LC_COLLATE='en_US.UTF-8' LC_CTYPE='en_US.UTF-8';\n" .
                    'psql -U user %s < backup.sql',
                        $databaseName,
                        $databaseName,
                        $databaseName,
                        $databaseName,
                    ),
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

    private function createCollationCtypeMismatchIssue(string $collation, string $ctype): DatabaseConfigIssue
    {
        return new DatabaseConfigIssue([
            'title'       => 'Database collation and ctype mismatch',
            'description' => sprintf(
                'Database has collation <code>%s</code> but ctype <code>%s</code>. ' .
                'Sorting follows one locale and case conversion another, so ORDER BY and LOWER() disagree.',
                htmlspecialchars($collation, ENT_NOQUOTES),
                htmlspecialchars($ctype, ENT_NOQUOTES),
            ),
            'severity'   => 'info',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'Collation/Ctype',
                    'current_value' => sprintf('LC_COLLATE=%s, LC_CTYPE=%s', $collation, $ctype),
                    'recommended_value' => 'Both should match (e.g., both en_US.UTF-8)',
                    'description' => 'Use matching collation and ctype when creating databases',
                    'fix_command' => "-- For future databases:\nCREATE DATABASE newdb ENCODING 'UTF8' LC_COLLATE='en_US.UTF-8' LC_CTYPE='en_US.UTF-8';",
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
    private function getForeignKeyCollationMismatches(): array
    {
        $sql = <<<SQL
                SELECT
                    tc.table_name as child_table,
                    kcu.column_name as child_column,
                    ccu.table_name as parent_table,
                    ccu.column_name as parent_column,
                    c1.collation_name as child_collation,
                    c2.collation_name as parent_collation
                FROM information_schema.table_constraints tc
                JOIN information_schema.key_column_usage kcu
                    ON tc.constraint_name = kcu.constraint_name
                    AND tc.table_schema = kcu.table_schema
                JOIN information_schema.constraint_column_usage ccu
                    ON ccu.constraint_name = tc.constraint_name
                    AND ccu.table_schema = tc.table_schema
                JOIN information_schema.columns c1
                    ON c1.table_name = tc.table_name
                    AND c1.column_name = kcu.column_name
                JOIN information_schema.columns c2
                    ON c2.table_name = ccu.table_name
                    AND c2.column_name = ccu.column_name
                WHERE tc.constraint_type = 'FOREIGN KEY'
                  AND tc.table_schema = 'public'
                  AND c1.collation_name IS NOT NULL
                  AND c2.collation_name IS NOT NULL
                  AND c1.collation_name != c2.collation_name
            SQL;

        $result = $this->connection->executeQuery($sql);

        return $this->databasePlatformDetector->fetchAllAssociative($result);
    }

    /**
     * @param array<mixed> $mismatches
     */
    private function createForeignKeyCollationIssue(array $mismatches): DatabaseConfigIssue
    {
        $mismatchList = array_slice($mismatches, 0, 3);
        $chipList = implode('; ', array_map(
            fn (array $mismatch): string => sprintf(
                '%s (%s) -> %s (%s)',
                DescriptionHighlighter::code($mismatch['child_table'] . '.' . $mismatch['child_column']),
                DescriptionHighlighter::code((string) ($mismatch['child_collation'] ?? 'default')),
                DescriptionHighlighter::code($mismatch['parent_table'] . '.' . $mismatch['parent_column']),
                DescriptionHighlighter::code((string) ($mismatch['parent_collation'] ?? 'default')),
            ),
            $mismatchList,
        ));

        if (count($mismatches) > 3) {
            $chipList .= sprintf('; ... and %d more', count($mismatches) - 3);
        }

        return new DatabaseConfigIssue([
            'title'       => sprintf('%d foreign key collation mismatches detected', count($mismatches)),
            'description' => sprintf(
                '%d foreign keys join columns with different collations: %s. ' .
                'Comparisons on these keys need a conversion, which prevents index use and can fail.',
                count($mismatches),
                $chipList,
            ),
            'severity'   => 'warning',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'Foreign key collations',
                    'current_value' => 'Mismatched collations',
                    'recommended_value' => 'Matching collations',
                    'description' => 'Alter columns to use matching collations',
                    'fix_command' => "-- Example fix (adjust data type as needed):\nALTER TABLE child_table ALTER COLUMN child_column TYPE varchar(255) COLLATE \"en_US.UTF-8\";",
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

    private function hasICUCollationSupport(): bool
    {
        try {
            $sql    = "SELECT COUNT(*) as count FROM pg_collation WHERE collprovider = 'i' LIMIT 1";
            $result = $this->connection->executeQuery($sql);
            $row    = $this->databasePlatformDetector->fetchAssociative($result);

            return ($row['count'] ?? 0) > 0;
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return false;
        }
    }

    private function isUsingICUCollations(): bool
    {
        try {
            $sql = <<<SQL
                    SELECT datcollation, datcollversion
                    FROM pg_database
                    WHERE datname = current_database()
                      AND datcollation LIKE 'und-%'
                SQL;

            $result = $this->connection->executeQuery($sql);
            $row    = $this->databasePlatformDetector->fetchAssociative($result);

            return false !== $row;
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return false;
        }
    }

    private function createICUCollationSuggestionIssue(): DatabaseConfigIssue
    {
        return new DatabaseConfigIssue([
            'title'       => 'Database using libc collation provider',
            'description' => 'The database uses the libc collation provider although PostgreSQL supports ICU. ' .
                'libc collations depend on the operating system, so sorting can change after an OS upgrade and corrupt indexes.',
            'severity'   => 'info',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Configuration/configuration',
                context: [
                    'setting' => 'Collation provider',
                    'current_value' => 'libc',
                    'recommended_value' => 'ICU',
                    'description' => 'Use ICU collations for new databases',
                    'fix_command' => "-- For new databases (PostgreSQL 15+):\nCREATE DATABASE newdb LOCALE_PROVIDER = icu ICU_LOCALE = 'en-US';",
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
