<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Template;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Prepares a call trace for the profiler panel: {{ issue.getBacktrace()|dd_trace }}.
 */
final class TraceExtension extends AbstractExtension
{
    private readonly CodeExcerpt $excerpt;

    public function __construct()
    {
        $this->excerpt = new CodeExcerpt();
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('dd_trace', self::frames(...)),
            // {{ frames|dd_code(title, joins, whether the first application frame runs the query) }}
            new TwigFilter('dd_code', $this->excerpt->render(...)),
            // {{ sql|doctrine_format_sql(true)|dd_sql(joins) }}
            new TwigFilter('dd_sql', SqlExcerpt::render(...), ['is_safe' => ['html']]),
            new TwigFilter('dd_sql_summary', SqlExcerpt::summary(...)),
        ];
    }

    /**
     * One entry per file and line, with the method that contains the line and whether it is application code.
     * A compiled Twig template is replaced by the template and line it comes from.
     *
     * @param array<mixed>|null $trace
     * @return list<array{file: string, line: int, method: ?string, call: ?string, app: bool}>
     */
    public static function frames(?array $trace): array
    {
        $trace = array_values($trace ?? []);
        $frames = [];

        foreach ($trace as $index => $frame) {
            if (!\is_array($frame) || !\is_string($frame['file'] ?? null) || '' === $frame['file']) {
                continue;
            }

            // PHP names the method called at this line; the method that contains the line is in the next frame.
            // A single frame is a location made by an analyzer, which names its own class and method.
            $container = 1 === \count($trace) ? $frame : ($trace[$index + 1] ?? []);
            $method = \is_array($container) ? self::methodName($container) : null;
            $file = $frame['file'];
            $line = (int) ($frame['line'] ?? 0);

            $template = self::templateLine($file, $line);
            if (null !== $template) {
                [$file, $line] = $template;
                $method = null;
                // The blocks of one template call each other from the same line.
                $previous = end($frames);
                if (false !== $previous && $file === $previous['file'] && $line === $previous['line']) {
                    continue;
                }
            }

            $frames[] = [
                'file' => $file,
                'line' => $line,
                'method' => $method,
                'call' => \is_string($frame['function'] ?? null) ? $frame['function'] : null,
                'app' => 1 !== preg_match('#/vendor/|/var/cache/|/public/index\.php$|/bin/console$#', str_replace('\\', '/', $file)),
            ];
        }

        return $frames;
    }

    /**
     * Twig writes the template path and "// line N" marks in the PHP file it compiles.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function templateLine(string $file, int $line): ?array
    {
        if (!str_contains($file, 'twig') || str_contains(str_replace('\\', '/', $file), '/vendor/') || !is_file($file)) {
            return null;
        }

        $code = (string) file_get_contents($file);
        if (1 !== preg_match('/new Source\("(?:[^"\\\\]|\\\\.)*", "(?:[^"\\\\]|\\\\.)*", "((?:[^"\\\\]|\\\\.)+)"\)/', $code, $source)) {
            return null;
        }

        $before = implode("\n", \array_slice(explode("\n", $code), 0, $line));
        if (0 === preg_match_all('#^\s*// line (\d+)$#m', $before, $marks)) {
            return null;
        }

        return [stripcslashes($source[1]), (int) end($marks[1])];
    }

    /**
     * @param array<mixed> $frame
     */
    private static function methodName(array $frame): ?string
    {
        $class = \is_string($frame['class'] ?? null) ? $frame['class'] : '';
        $function = \is_string($frame['function'] ?? null) ? $frame['function'] : '';
        $shortClass = substr((string) strrchr('\\' . $class, '\\'), 1);

        if ('' === $function) {
            return '' === $shortClass ? null : $shortClass;
        }

        $name = ('' === $shortClass ? '' : $shortClass . '::') . $function;

        return str_starts_with($function, '$') ? $name : $name . '()';
    }
}
