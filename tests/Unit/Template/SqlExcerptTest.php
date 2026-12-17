<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Template;

use AhmedBhs\DoctrineDoctor\Template\SqlExcerpt;
use Doctrine\SqlFormatter\HtmlHighlighter;
use Doctrine\SqlFormatter\SqlFormatter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SqlExcerptTest extends TestCase
{
    #[Test]
    public function it_folds_a_long_column_list_and_keeps_every_column(): void
    {
        $html = $this->render('SELECT e.id AS id_0, COUNT(e.a) AS b, (SELECT MAX(x.id) FROM x WHERE x.a = e.a) AS c, e.d AS d FROM event e WHERE e.id = ?');

        self::assertMatchesRegularExpression('#<details class="dd-sql-columns"><summary>.*SELECT.*<span>4 columns</span></summary>.*MAX.*</details><div><span class="keyword">FROM#s', $html);
    }

    #[Test]
    public function it_leaves_a_short_query_as_it_is(): void
    {
        self::assertStringNotContainsString('<details', $this->render('SELECT e.id, e.name FROM event e'));
        self::assertStringContainsString('UPDATE', $this->render('UPDATE event SET a = ?, b = ?, c = ?, d = ?, e = ? WHERE id = ?'));
    }

    #[Test]
    public function it_marks_only_the_join_of_the_finding(): void
    {
        $html = $this->render(
            'SELECT u0_.id FROM comments u0_ LEFT JOIN users u1_ ON u0_.a = u1_.id LEFT JOIN users u2_ ON u0_.b = u2_.id',
            [['names' => ['author'], 'parent' => null, 'alias' => 'u2_']],
        );

        self::assertSame(1, preg_match_all('#<div class="dd-code-cause">(.*)\n</div>#', $html, $matches));
        self::assertStringContainsString('LEFT JOIN users u2_', strip_tags($matches[1][0]));
    }

    #[Test]
    public function it_shortens_a_long_list_of_parameters(): void
    {
        $text = strip_tags($this->render('SELECT e.id FROM event e WHERE e.id IN (' . implode(', ', array_fill(0, 40, '?')) . ') AND e.a = ?'));

        self::assertStringContainsString('? × 40', $text);
        self::assertStringContainsString('AND e.a = ?', $text);
    }

    #[Test]
    public function it_names_a_closed_query(): void
    {
        self::assertSame('SELECT Event · 2 JOIN', SqlExcerpt::summary('SELECT e.id FROM Event e LEFT JOIN a ON 1 = 1 LEFT JOIN b ON 1 = 1'));
        self::assertSame('UPDATE event', SqlExcerpt::summary('UPDATE event SET a = 1'));
        self::assertSame('INSERT event', SqlExcerpt::summary('INSERT INTO event (a) VALUES (1)'));
        self::assertSame('"START TRANSACTION"', SqlExcerpt::summary('"START TRANSACTION"'));
    }

    /**
     * @param list<array{names: list<string>, parent: ?string, alias?: string}> $joins
     */
    private function render(string $sql, array $joins = []): string
    {
        // What the doctrine_format_sql filter does.
        $formatter = new SqlFormatter(new HtmlHighlighter([HtmlHighlighter::HIGHLIGHT_RESERVED => 'class="keyword"']));

        return SqlExcerpt::render($formatter->format($sql), $joins);
    }
}
