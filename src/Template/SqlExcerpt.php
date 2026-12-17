<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Template;

use AhmedBhs\DoctrineDoctor\Translation\Translator;

/**
 * Makes a query formatted by DoctrineBundle quick to read: FROM, JOIN and WHERE come into view because the column
 * list is folded, a long list of parameters takes one line, and the joins of the finding stand out.
 */
final class SqlExcerpt
{
    private const int COLUMNS_SHOWN = 3;

    private const int PARAMETERS_SHOWN = 3;

    /**
     * @param string $formatted HTML of the doctrine_format_sql filter
     * @param list<array{names: list<string>, parent: ?string, alias?: string}> $joins the joins the finding is about
     */
    public static function render(string $formatted, array $joins = []): string
    {
        $lines = explode("\n", (string) preg_replace('#^\s*<pre[^>]*>|</pre>\s*$#', '', $formatted));
        $texts = array_map(self::text(...), $lines);
        $from = array_search('FROM', $texts, true);
        $columns = \is_int($from) && 'SELECT' === $texts[0]
            ? 1 + \count(preg_grep('/^ {2}\S.*,$/', \array_slice($texts, 1, $from - 1)) ?: [])
            : 0;

        $html = '';
        $index = 0;
        if (\is_int($from) && $columns > self::COLUMNS_SHOWN) {
            $html = '<details class="dd-sql-columns"><summary>' . $lines[0] . ' <span>' . sprintf(Translator::trans('%d columns'), $columns) . '</span></summary>'
                . implode('', array_map(self::line(...), \array_slice($lines, 1, $from - 1))) . '</details>';
            $index = $from;
        }

        for ($count = \count($lines); $index < $count; ++$index) {
            $end = $index;
            $parameters = 0;
            while ($end < $count && 1 === preg_match('/^[\s?,]*\?[\s?,]*$/', $texts[$end])) {
                $parameters += substr_count($texts[$end], '?');
                ++$end;
            }
            if ($parameters > self::PARAMETERS_SHOWN) {
                $html .= self::line(self::indent($texts[$index]) . '? × ' . $parameters);
                $index = $end - 1;
                continue;
            }

            $html .= self::line($lines[$index], self::isJoinOf($texts[$index], $joins));
        }

        return '<div class="dd-sql highlight">' . $html . '</div>';
    }

    /**
     * What a closed query shows: "SELECT Event · 5 JOIN".
     */
    public static function summary(string $sql): string
    {
        if (1 !== preg_match('/^\s*(UPDATE|\w+\b.*?\b(?:FROM|INTO))\s+[`"\[]?([\w.]+)/is', $sql, $match)) {
            return substr(trim($sql), 0, 60);
        }

        $joins = preg_match_all('/\bJOIN\b/i', $sql);

        return strtoupper((string) strtok($match[1], " \n\t")) . ' ' . $match[2] . ($joins > 0 ? ' · ' . $joins . ' JOIN' : '');
    }

    private static function line(string $html, bool $cause = false): string
    {
        return '<div' . ($cause ? ' class="dd-code-cause"' : '') . '>' . ('' === $html ? ' ' : $html) . "\n</div>";
    }

    private static function text(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES);
    }

    private static function indent(string $text): string
    {
        return substr($text, 0, strspn($text, ' '));
    }

    /**
     * @param list<array{names: list<string>, parent: ?string, alias?: string}> $joins
     */
    private static function isJoinOf(string $text, array $joins): bool
    {
        return 1 === preg_match('/\bJOIN\s+[`"]?[\w.]+[`"]?\s+(?:AS\s+)?[`"]?(\w+)/i', $text, $match)
            && \in_array($match[1], array_column($joins, 'alias'), true);
    }
}
