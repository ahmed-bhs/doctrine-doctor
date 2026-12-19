<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Infrastructure\Cache;

use AhmedBhs\DoctrineDoctor\Infrastructure\Cache\SqlParserCache;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SqlParserCacheTest extends TestCase
{
    protected function setUp(): void
    {
        SqlParserCache::clear();
    }

    protected function tearDown(): void
    {
        SqlParserCache::clear();
        SqlParserCache::useDirectory(null);
    }

    #[Test]
    public function it_parses_sql(): void
    {
        $parser = SqlParserCache::parse('SELECT u.id FROM users u WHERE u.id = 1');

        self::assertInstanceOf(SelectStatement::class, $parser->statements[0]);
    }

    #[Test]
    public function it_returns_the_same_parser_for_the_same_sql(): void
    {
        $sql = 'SELECT u.id FROM users u WHERE u.id = 1';

        self::assertSame(SqlParserCache::parse($sql), SqlParserCache::parse($sql));
    }

    #[Test]
    public function it_returns_distinct_parsers_for_distinct_sql(): void
    {
        self::assertNotSame(
            SqlParserCache::parse('SELECT id FROM users'),
            SqlParserCache::parse('SELECT id FROM orders'),
        );
    }

    #[Test]
    public function it_evicts_the_oldest_entry_when_full(): void
    {
        $first = SqlParserCache::parse('SELECT 0');

        for ($i = 1; $i <= 512; ++$i) {
            SqlParserCache::parse('SELECT ' . $i);
        }

        self::assertNotSame($first, SqlParserCache::parse('SELECT 0'));
    }

    #[Test]
    public function clear_drops_cached_parsers(): void
    {
        $sql = 'SELECT id FROM users';
        $parser = SqlParserCache::parse($sql);

        SqlParserCache::clear();

        self::assertNotSame($parser, SqlParserCache::parse($sql));
    }

    #[Test]
    public function it_reads_statements_parsed_by_an_earlier_request_from_disk(): void
    {
        $directory = $this->directory();
        $sql = 'SELECT u.id FROM users u WHERE u.id = ? ORDER BY u.id LIMIT 10';
        SqlParserCache::useDirectory($directory);
        $parsed = SqlParserCache::parse($sql);

        SqlParserCache::clear();
        $fromDisk = SqlParserCache::parse($sql);

        self::assertNotSame($parsed, $fromDisk);
        self::assertSame($parsed->statements[0]->build(), $fromDisk->statements[0]->build());
        self::assertCount(1, glob($directory . '/*/*.sql') ?: []);
    }

    #[Test]
    public function it_keeps_the_newest_files_up_to_the_limit(): void
    {
        $directory = $this->directory();
        SqlParserCache::useDirectory($directory, 3);

        for ($i = 1; $i <= 5; ++$i) {
            SqlParserCache::parse('SELECT ' . $i);
            touch($this->onlyFile($directory, hash('xxh128', 'SELECT ' . $i)), $i);
        }

        SqlParserCache::prune();

        $kept = array_map(static fn (string $file): string => basename($file, '.sql'), glob($directory . '/*/*.sql') ?: []);
        sort($kept);
        $expected = [hash('xxh128', 'SELECT 3'), hash('xxh128', 'SELECT 4'), hash('xxh128', 'SELECT 5')];
        sort($expected);
        self::assertSame($expected, $kept);
    }

    #[Test]
    public function it_removes_the_files_of_other_parser_versions(): void
    {
        $directory = $this->directory();
        mkdir($directory . '/5.0.0', 0o777, true);
        file_put_contents($directory . '/5.0.0/old.sql', 'old');
        SqlParserCache::useDirectory($directory);

        SqlParserCache::parse('SELECT id FROM users');

        self::assertDirectoryDoesNotExist($directory . '/5.0.0');
        self::assertCount(1, glob($directory . '/*/*.sql') ?: []);
    }

    #[Test]
    public function it_parses_again_when_the_file_is_unreadable(): void
    {
        $directory = $this->directory();
        $sql = 'SELECT id FROM users';
        SqlParserCache::useDirectory($directory);
        SqlParserCache::parse($sql);
        file_put_contents($this->onlyFile($directory, '*'), 'broken');

        SqlParserCache::clear();

        self::assertInstanceOf(SelectStatement::class, SqlParserCache::parse($sql)->statements[0]);
    }

    private function onlyFile(string $directory, string $name): string
    {
        $files = glob($directory . '/*/' . $name . '.sql') ?: [];
        self::assertCount(1, $files);

        return $files[0];
    }

    private function directory(): string
    {
        $directory = sys_get_temp_dir() . '/doctrine_doctor_sql_' . bin2hex(random_bytes(4));
        register_shutdown_function(static function () use ($directory): void {
            foreach (glob($directory . '/*/*') ?: [] as $file) {
                unlink($file);
            }

            foreach (glob($directory . '/*') ?: [] as $folder) {
                rmdir($folder);
            }

            @rmdir($directory);
        });

        return $directory;
    }
}
