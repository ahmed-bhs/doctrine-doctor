<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Parser\Visitor;

use AhmedBhs\DoctrineDoctor\Analyzer\Parser\PhpCodeParser;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class SqlInjectionPatternVisitorTest extends TestCase
{
    private PhpCodeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PhpCodeParser();
    }

    public function test_detects_interpolation_with_curly_braces(): void
    {
        $method = new ReflectionMethod(TestClass::class, 'methodWithCurlyBraceInterpolation');
        $patterns = $this->parser->detectSqlInjectionPatterns($method);

        self::assertTrue($patterns['interpolation'], 'Should detect {$var} interpolation');
    }

    public function test_detects_sprintf_with_get_parameter(): void
    {
        $method = new ReflectionMethod(TestClass::class, 'methodWithSprintfAndGet');
        $patterns = $this->parser->detectSqlInjectionPatterns($method);

        self::assertTrue($patterns['sprintf'], 'Should detect sprintf with $_GET');
    }

    public function test_detects_a_procedure_call_built_by_concatenation(): void
    {
        $patterns = $this->parser->detectSqlInjectionPatterns(new ReflectionMethod(TestClass::class, 'callProcedure'));

        self::assertTrue($patterns['concatenation']);
    }

    public function test_text_appended_with_variables_is_not_sql(): void
    {
        $patterns = $this->parser->detectSqlInjectionPatterns(new ReflectionMethod(TestClass::class, 'describe'));

        self::assertFalse($patterns['concatenation']);
    }

    public function test_a_keyword_inside_a_word_is_not_sql(): void
    {
        $patterns = $this->parser->detectSqlInjectionPatterns(new ReflectionMethod(TestClass::class, 'selectedLabel'));

        self::assertFalse($patterns['concatenation']);
    }
}

class TestClass
{
    private int $id = 1;

    public function methodWithCurlyBraceInterpolation(\Doctrine\DBAL\Connection $connection): void
    {
        $status = 5;
        $sql = "UPDATE products SET status = {$status} WHERE id = {$this->id}";
        $connection->executeStatement($sql);
    }

    public function methodWithSprintfAndGet(\Doctrine\DBAL\Connection $connection): void
    {
        $email = $_GET['email'] ?? '';
        $sql = sprintf("SELECT * FROM users WHERE email = '%s'", $email);
        $connection->executeQuery($sql);
    }

    public function callProcedure(\Doctrine\DBAL\Connection $connection, string $id): void
    {
        $connection->prepare('CALL analyse_debit(' . $id . ')')->executeQuery();
    }

    public function describe(string $name, \DOMXPath $xpath): string
    {
        $query = '';
        $query .= 'Brouillon' . "\n";
        $query .= ' sur ' . $name . ' du lundi';
        $xpath->query('//*[@style]');

        return $query;
    }

    public function selectedLabel(\Doctrine\DBAL\Connection $connection, string $label): void
    {
        $connection->prepare('Updated selection: ' . $label);
    }
}
