<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Infrastructure\Cache;

use Composer\InstalledVersions;
use PhpMyAdmin\SqlParser\Parser;

/**
 * Shared cache of parsed SQL statements.
 *
 * Every runtime analyzer used to run `new Parser($sql)` on its own, so a request
 * with N queries and ~40 analyzers parsed each statement dozens of times. With
 * 149 queries this alone cost several seconds per request, and pushed requests
 * past max_execution_time on SAPIs without fastcgi_finish_request (Apache mod_php),
 * where the analysis runs before the response is sent.
 *
 * Parsed statements are treated as read-only by all callers, so one Parser
 * instance per distinct SQL string is shared. The cache is bounded to keep
 * memory stable in long-running processes.
 *
 * With a directory, the statements are also kept on disk between requests:
 * parsing costs ~3.4 ms for a 1 100 character query, reading it back ~0.04 ms,
 * and the ORM sends the same SQL on every page. The directory keeps at most
 * $maxFiles queries, the oldest go first.
 */
final class SqlParserCache
{
    private const int MAX_ENTRIES = 512;

    private const int PRUNE_EVERY = 50;

    /**
     * @var array<string, Parser>
     */
    private static array $cache = [];

    private static ?string $directory = null;

    private static int $maxFiles = 2000;

    private static int $writes = 0;

    public static function parse(string $sql): Parser
    {
        $key = hash('xxh128', $sql);

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        if (\count(self::$cache) >= self::MAX_ENTRIES) {
            // FIFO eviction: drop the oldest entry
            unset(self::$cache[array_key_first(self::$cache)]);
        }

        return self::$cache[$key] = self::fromDisk($key) ?? self::parseAndStore($sql, $key);
    }

    public static function clear(): void
    {
        self::$cache = [];
    }

    public static function useDirectory(?string $directory, int $maxFiles = 2000): void
    {
        self::$directory = null === $directory ? null : rtrim($directory, '/') . '/' . self::version();
        self::$maxFiles = $maxFiles;
        self::$writes = 0;
    }

    public static function prune(): void
    {
        if (null === self::$directory) {
            return;
        }

        self::quietly(static function (): void {
            $directory = (string) self::$directory;

            foreach (glob(\dirname($directory) . '/*', GLOB_ONLYDIR) ?: [] as $otherVersion) {
                if ($otherVersion !== $directory) {
                    array_map(unlink(...), glob($otherVersion . '/*') ?: []);
                    rmdir($otherVersion);
                }
            }

            $files = glob($directory . '/*.sql') ?: [];

            if (\count($files) <= self::$maxFiles) {
                return;
            }

            $ages = array_map(static fn (string $file): int => (int) filemtime($file), $files);
            array_multisort($ages, $files);
            array_map(unlink(...), \array_slice($files, 0, \count($files) - self::$maxFiles));
        });
    }

    private static function fromDisk(string $key): ?Parser
    {
        $file = null === self::$directory ? '' : self::$directory . '/' . $key . '.sql';

        if ('' === $file || !is_file($file)) {
            return null;
        }

        $statements = self::quietly(static function () use ($file): mixed {
            $inflated = gzinflate((string) file_get_contents($file));

            return false === $inflated ? null : unserialize($inflated);
        });

        if (!\is_array($statements)) {
            return null;
        }

        $parser = new Parser();
        $parser->statements = $statements;

        return $parser;
    }

    private static function parseAndStore(string $sql, string $key): Parser
    {
        $parser = new Parser($sql);

        if (null === self::$directory || [] !== $parser->errors) {
            return $parser;
        }

        $directory = self::$directory;
        self::quietly(static function () use ($directory, $key, $parser): void {
            if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
                return;
            }

            $file = $directory . '/' . $key . '.sql';
            $temporary = $file . '.' . bin2hex(random_bytes(4));

            if (false !== file_put_contents($temporary, gzdeflate(serialize($parser->statements), 1)) && !rename($temporary, $file)) {
                unlink($temporary);
            }
        });

        if (0 === self::$writes++ % self::PRUNE_EVERY) {
            self::prune();
        }

        return $parser;
    }

    /**
     * Runs file operations whose failure only means a cache miss: another
     * process may have removed the file, or the directory is read-only.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T|null
     */
    private static function quietly(callable $operation): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function version(): string
    {
        $version = class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('phpmyadmin/sql-parser')
            ? InstalledVersions::getVersion('phpmyadmin/sql-parser')
            : null;

        return preg_replace('/\W/', '_', $version ?? 'unknown') ?? 'unknown';
    }
}
