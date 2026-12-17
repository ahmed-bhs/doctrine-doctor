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
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * The code behind a trace. The line PHP reports is where a query runs, often far below the lines that cause the
 * finding, or in another class: QueryOrigin finds those, and they are shown with it.
 *
 * @phpstan-import-type Frame from QueryOrigin
 * @phpstan-type Join array{names: list<string>, parent: ?string, alias?: string}
 * @phpstan-type Mark array{0: int, 1: int, 2: ?string}
 */
final readonly class CodeExcerpt
{
    private const int CONTEXT = 2;

    /** What to look for in the lines that build the query: finding title => [code, note]. The first match wins. */
    private const array CLAUSES = [
        '/\bOR\b|NULL Comparison|LIKE|Predicate|IN List/' => ['/->\s*(?i:(?:and|or)?(?:where|having))\(.*|\b(?:WHERE|AND|OR|HAVING)\b.*/', 'Filters here'],
        '/ORDER BY/' => ['/->\s*(?i:(?:add)?orderBy)\(.*|\b(?i:ORDER BY)\b.*/', 'Sorts here'],
        '/JOIN|Eager/' => ['/->\s*(?i:(?!find|get|has|is)\w*join\w*)\(.*|\b(?:JOIN|(?i:(?:left|inner)\s+join))\b.*/', 'Adds a JOIN'],
    ];

    // Calls that run their callback once per element.
    private const array ITERATING = ['array_map', 'array_filter', 'array_walk', 'array_reduce', 'usort', 'uasort', 'uksort', 'map', 'filter', 'forall', 'foreach', 'each', 'reduce', 'exists', 'partition', 'findfirst'];

    // Form options whose callback Symfony calls once per choice.
    private const array CHOICE_CALLBACKS = ['choice_label', 'choice_attr', 'choice_value', 'choice_filter', 'group_by', 'preferred_choices', 'choice_translation_parameters'];

    // Findings about one kind of condition: the filters that hold it, when one does.
    private const array NARROWER = [
        '/LIKE/' => '/\bLIKE\b|->\s*like\(/i',
    ];

    private const string REPEATED = '/N\+1|Lazy Loading|Loop|Frequent Query|Full Entity Loading/i';

    private SourceFiles $files;

    private QueryOrigin $origin;

    public function __construct()
    {
        $this->files = new SourceFiles();
        $this->origin = new QueryOrigin($this->files);
    }

    /**
     * @param array<int, Frame> $frames
     * @param list<Join> $joins the joins the finding is about, all of them when empty
     * @param bool $runsQuery whether the first application frame runs a query, whose construction is worth showing
     * @return array<int, list<array{file: string, line: int, html: string}>> by application frame: its own code, then the code it gets the query from
     */
    public function render(array $frames, string $title, array $joins, bool $runsQuery): array
    {
        $frames = array_filter($frames, fn (array $frame): bool => !$frame['app'] || $this->hasLine($frame['file'], $frame['line']));
        $application = array_filter($frames, static fn (array $frame): bool => $frame['app']);
        $causes = $runsQuery && [] !== $application ? $this->causes($frames, array_key_first($application), $title, $joins) : [];

        $excerpts = [];
        foreach ($application as $index => $frame) {
            ['file' => $file, 'line' => $line] = $frame;
            $lines = $this->lines($file);
            $call = $this->origin->callAt($file, $line, $frame['call']) ?? $this->origin->functionCallAt($file, $line, $frame['call']);
            $start = $call instanceof Node ? $call->name->getStartFilePos() - $this->offset($lines, $line) : null;
            // The call ends at its closing parenthesis, or goes on below: the line is underlined to its end then.
            $end = $call instanceof Node ? $call->getEndFilePos() + 1 - $this->offset($lines, $line) : null;
            // line => [start, end, note]: the part to underline, in bytes from the start of the line.
            $marks = [$line => [...$this->span($lines[$line - 1], $start, $end), $runsQuery && $index === array_key_first($application) ? 'Runs the query' : null]] + ($causes[$index][$file] ?? []);

            $loop = 1 === preg_match(self::REPEATED, $title) ? $this->loop($file, $line) : null;
            if (null !== $loop) {
                $marks += [$loop[0] => [...$this->span($lines[$loop[0] - 1], null), $loop[1]]];
            }

            $excerpts[$index] = [['file' => $file, 'line' => $line, 'html' => $this->html($file, $line, $marks)]];
            foreach ($causes[$index] ?? [] as $other => $marks) {
                if ($other !== $file) {
                    $excerpts[$index][] = ['file' => $other, 'line' => min(array_keys($marks)), 'html' => $this->html($other, null, $marks)];
                }
            }
        }

        return $excerpts;
    }

    /**
     * Lines that build the query and match the finding.
     *
     * @param array<int, Frame> $frames
     * @param list<Join> $joins
     * @return array<int, array<string, non-empty-array<int, Mark>>> marks by frame, then file
     */
    private function causes(array $frames, int $index, string $title, array $joins): array
    {
        [$pattern, $note] = [] !== $joins
            ? self::CLAUSES['/JOIN|Eager/']
            : array_find(self::CLAUSES, static fn (array $clause, string $finding): bool => 1 === preg_match($finding, $title)) ?? [null, ''];
        if (null === $pattern) {
            return [];
        }

        $clauses = [];
        foreach ($this->origin->find($frames, $index) as $range) {
            $lines = $this->lines($range['file']);
            for ($number = $range['start']; $number <= $range['end']; ++$number) {
                $text = $lines[$number - 1] ?? '';
                if (1 !== preg_match('#^\s*(?://|\*|/\*)#', $text) && 1 === preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                    $key = $range['file'] . ':' . $number;
                    $clauses[$key] ??= ['key' => $key, 'frame' => $range['frame'], 'file' => $range['file'], 'line' => $number, 'text' => $match[0][0], 'at' => $match[0][1]];
                }
            }
        }

        $narrower = array_find(self::NARROWER, static fn (string $pattern, string $finding): bool => 1 === preg_match($finding, $title));
        if (null !== $narrower) {
            $matching = array_filter($clauses, fn (array $clause): bool => 1 === preg_match($narrower, $this->lines($clause['file'])[$clause['line'] - 1]));
            $clauses = [] === $matching ? $clauses : $matching;
        }

        $causes = [];
        foreach ($this->aboutJoins(array_column($clauses, 'text', 'key'), $joins) as $key) {
            $clause = $clauses[$key];
            $text = $this->lines($clause['file'])[$clause['line'] - 1];
            $causes[$clause['frame']][$clause['file']][$clause['line']] = [...$this->span($text, $clause['at']), $note];
        }

        return $causes;
    }

    /**
     * Keeps the clauses that add these joins. One that is not found may be written in a way not understood here:
     * every clause is kept then, rather than pointing to the wrong one.
     *
     * @param array<string, string> $clauses code by key
     * @param list<Join> $joins
     * @return list<string> keys
     */
    private function aboutJoins(array $clauses, array $joins): array
    {
        // "'order.customer', 'c'" and "JOIN order.customer c": the alias c stands for "customer".
        $aliases = [];
        foreach ($clauses as $clause) {
            if (1 === preg_match('/\b\w+\.(\w+)[\'"]?(?:\s*,\s*[\'"]|\s+(?:AS\s+)?)(\w+)/i', $clause, $match)) {
                $aliases[$match[2]] = $match[1];
            }
        }

        $kept = [];
        foreach ($joins as $join) {
            $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $join['names']));
            $matching = array_filter($clauses, static fn (string $clause): bool => 1 === preg_match('/(?<![\w$])(?:' . $names . ')(?=[\'"`\s,:)])/', (string) preg_replace('/^.*?\bjoin\w*\W/i', '', $clause)));
            if ([] === $matching) {
                return array_keys($clauses);
            }

            // The same association name can exist on two entities: the one it starts from tells them apart.
            $sameParent = array_filter($matching, static fn (string $clause): bool => 1 === preg_match('/\b(\w+)\.(?:' . $names . ')\b/', $clause, $match) && $join['parent'] === ($aliases[$match[1]] ?? null));
            $kept += [] === $sameParent ? $matching : $sameParent;
        }

        return array_keys([] === $kept ? $clauses : $kept);
    }

    private function hasLine(string $file, int $line): bool
    {
        return $line > 0 && is_file($file) && is_readable($file) && isset($this->lines($file)[$line - 1]);
    }

    /**
     * @return list<string>
     */
    private function lines(string $file): array
    {
        return explode("\n", $this->files->code($file));
    }

    /**
     * The innermost code that repeats this line: a loop statement, a call that runs a callback for each element,
     * or a form option whose callback runs for each choice.
     *
     * @return array{0: int, 1: string}|null line and note
     */
    private function loop(string $file, int $line): ?array
    {
        if ([] === $this->files->tree($file)) {
            $twig = $this->twigLoop($this->lines($file), $line);

            return null === $twig ? null : [$twig, 'Loop'];
        }

        $found = [];
        foreach ($this->files->around($file, $line, Stmt::class) as $node) {
            if (($node instanceof Stmt\Foreach_ || $node instanceof Stmt\For_ || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_) && $node->getStartLine() < $line) {
                $found[] = [$node->getStartLine(), 'Loop'];
            }
        }

        foreach ($this->files->around($file, $line, Expr\CallLike::class) as $call) {
            $name = match (true) {
                $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => $call->name->getLast(),
                ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall) && $call->name instanceof Node\Identifier => $call->name->toString(),
                default => null,
            };
            if (null !== $name && \in_array(strtolower($name), self::ITERATING, true) && !$call->isFirstClassCallable()
                && [] !== array_filter($call->getArgs(), fn (Node\Arg $argument): bool => $this->wraps($argument->value, $line))) {
                $found[] = [$call->getStartLine(), 'Loop'];
            }
        }

        foreach ($this->files->around($file, $line, Node\ArrayItem::class) as $item) {
            if ($item->key instanceof Node\Scalar\String_ && \in_array($item->key->value, self::CHOICE_CALLBACKS, true) && $this->wraps($item->value, $line)) {
                $found[] = [$item->getStartLine(), 'Called for each choice'];
            }
        }

        usort($found, static fn (array $first, array $second): int => $second[0] <=> $first[0]);

        return $found[0] ?? null;
    }

    private function wraps(Node $node, int $line): bool
    {
        return ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) && $node->getStartLine() < $line && $line <= $node->getEndLine();
    }

    /**
     * @param list<string> $lines
     */
    private function twigLoop(array $lines, int $line): ?int
    {
        $closed = 0;
        for ($number = $line - 1; $number >= 1; --$number) {
            $closed += preg_match_all('/\{%[-~]?\s*endfor\b/', $lines[$number - 1]);
            $opened = preg_match_all('/\{%[-~]?\s*for\s/', $lines[$number - 1]);
            if ($opened > $closed) {
                return $number;
            }
            $closed -= $opened;
        }

        return null;
    }

    /**
     * @param list<string> $lines
     */
    private function offset(array $lines, int $line): int
    {
        return array_sum(array_map(\strlen(...), \array_slice($lines, 0, $line - 1))) + $line - 1;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function span(string $text, ?int $start, ?int $end = null): array
    {
        $lineEnd = \strlen(rtrim($text));

        return [$start ?? \strlen($text) - \strlen(ltrim($text)), null !== $end && $end > 0 ? min($end, $lineEnd) : $lineEnd];
    }

    /**
     * @param ?int $line the line that runs the query, if it is in this file
     * @param array<int, Mark> $marks
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function html(string $file, ?int $line, array $marks): string
    {
        $lines = $this->lines($file);
        $shown = [];
        foreach (array_keys($marks) as $number) {
            $context = $number === $line ? self::CONTEXT : 1;
            for ($near = max(1, $number - $context); $near <= min(\count($lines), $number + $context); ++$near) {
                $shown[$near] = true;
            }
        }
        ksort($shown);
        $shown = array_keys($shown);
        // An empty line next to a gap or at an end shows nothing.
        $shown = array_values(array_filter($shown, static fn (int $number): bool => isset($marks[$number]) || '' !== trim($lines[$number - 1])
            || (\in_array($number - 1, $shown, true) && \in_array($number + 1, $shown, true))));
        $written = array_filter($shown, static fn (int $number): bool => '' !== trim($lines[$number - 1]));
        $indent = [] === $written ? 0 : min(array_map(static fn (int $number): int => strspn($lines[$number - 1], " \t"), $written));

        $colours = [] === $this->files->tree($file) ? [] : $this->colours($this->files->code($file));
        $html = '';
        $previous = null;
        foreach ($shown as $number) {
            if (null !== $previous && $number > $previous + 1) {
                $html .= '<li class="dd-code-gap"></li>';
            }
            $mark = $marks[$number] ?? null;
            $class = $number === $line ? ' class="selected"' : (null !== $mark ? ' class="dd-code-cause"' : '');
            // Said once for lines that follow each other.
            $note = null !== ($mark[2] ?? null) && $mark[2] !== ($marks[$previous ?? 0][2] ?? null) ? '<small>' . htmlspecialchars(Translator::trans($mark[2]), ENT_QUOTES) . '</small>' : '';
            $html .= sprintf('<li value="%d"%s><code>%s</code>%s</li>', $number, $class, $this->lineHtml($lines[$number - 1], $colours[$number] ?? [], $mark, $indent), $note);
            $previous = $number;
        }

        return '<ol>' . $html . '</ol>';
    }

    /**
     * @param list<array{0: int, 1: int, 2: string}> $colours
     * @param Mark|null $mark
     */
    private function lineHtml(string $text, array $colours, ?array $mark, int $indent): string
    {
        $cuts = [$indent, \strlen($text), ...array_column($colours, 0), ...array_column($colours, 1)];
        if (null !== $mark) {
            array_push($cuts, $mark[0], $mark[1]);
        }
        $cuts = array_values(array_unique(array_filter($cuts, static fn (int $cut): bool => $cut >= $indent)));
        sort($cuts);

        $html = '';
        foreach ($cuts as $index => $start) {
            $end = $cuts[$index + 1] ?? $start;
            $piece = htmlspecialchars(substr($text, $start, $end - $start), ENT_QUOTES | ENT_SUBSTITUTE);
            $colour = array_find($colours, static fn (array $colour): bool => $colour[0] <= $start && $start < $colour[1]);
            if ('' !== $piece && null !== $colour) {
                $piece = '<span class="' . $colour[2] . '">' . $piece . '</span>';
            }
            $html .= '' !== $piece && null !== $mark && $mark[0] <= $start && $start < $mark[1] ? '<u>' . $piece . '</u>' : $piece;
        }

        // One stroke under the whole call, not one per coloured word.
        return str_replace('</u><u>', '', $html);
    }

    /**
     * @return array<int, list<array{0: int, 1: int, 2: string}>> coloured parts by line: start, end, class
     */
    private function colours(string $code): array
    {
        $colours = [];
        $column = 0;
        foreach (\PhpToken::tokenize($code) as $token) {
            $class = match (true) {
                $token->is([T_COMMENT, T_DOC_COMMENT]) => 'dd-code-comment',
                $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) => 'dd-code-string',
                $token->is(T_VARIABLE) => 'dd-code-variable',
                $token->id > 255 && 1 === preg_match('/^[a-z_]+$/i', $token->text) && !$token->is(T_STRING) => 'dd-code-keyword',
                default => null,
            };

            foreach (explode("\n", $token->text) as $index => $part) {
                $column = 0 === $index ? $column : 0;
                if (null !== $class && '' !== $part) {
                    $colours[$token->line + $index][] = [$column, $column + \strlen($part), $class];
                }
                $column += \strlen($part);
            }
        }

        return $colours;
    }
}
