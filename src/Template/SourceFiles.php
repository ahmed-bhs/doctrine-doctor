<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Template;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * The code and syntax tree of the files a trace goes through, each read once.
 */
final class SourceFiles
{
    /** @var array<string, array{0: string, 1: list<Node>}> */
    private array $files = [];

    /** @var array<string, list<Node>> nodes by file and type */
    private array $nodes = [];

    public function code(string $file): string
    {
        return $this->read($file)[0];
    }

    /**
     * @return list<Node> empty for a template, or a file that cannot be parsed
     */
    public function tree(string $file): array
    {
        return $this->read($file)[1];
    }

    /**
     * Nodes of this type around a line, from the outermost to the innermost.
     *
     * @template T of Node
     * @param class-string<T> $type
     * @return list<T>
     */
    public function around(string $file, int $line, string $type): array
    {
        $nodes = $this->nodes[$file . ':' . $type] ??= array_values(new NodeFinder()->findInstanceOf($this->tree($file), $type));

        return array_values(array_filter(
            $nodes,
            static fn (Node $node): bool => $node instanceof $type && $node->getStartLine() <= $line && $line <= $node->getEndLine(),
        ));
    }

    /**
     * @return list<Node\FunctionLike> from the innermost to the outermost
     */
    public function functionsAround(string $file, int $line): array
    {
        return array_reverse($this->around($file, $line, Node\FunctionLike::class));
    }

    /**
     * Twig writes the template path and "// line N" marks in the PHP file it compiles.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function templateLine(string $file, int $line): ?array
    {
        if (!str_contains($file, 'twig') || str_contains(str_replace('\\', '/', $file), '/vendor/') || !is_file($file)) {
            return null;
        }

        $code = (string) file_get_contents($file);
        // Possessive: the template source is copied in, a long one exhausts the JIT stack otherwise.
        if (1 !== preg_match('/new Source\("(?:[^"\\\\]++|\\\\.)*+", "(?:[^"\\\\]++|\\\\.)*+", "((?:[^"\\\\]++|\\\\.)++)"\)/', $code, $source)) {
            return null;
        }

        $before = implode("\n", \array_slice(explode("\n", $code), 0, $line));
        if (0 === preg_match_all('#^\s*// line (\d+)$#m', $before, $marks)) {
            return null;
        }

        return [stripcslashes($source[1]), (int) end($marks[1])];
    }

    /**
     * @return array{0: string, 1: list<Node>}
     */
    private function read(string $file): array
    {
        if (isset($this->files[$file])) {
            return $this->files[$file];
        }

        $code = is_file($file) && is_readable($file) ? str_replace("\r\n", "\n", (string) file_get_contents($file)) : '';

        try {
            $tree = str_ends_with($file, '.php') ? new ParserFactory()->createForNewestSupportedVersion()->parse($code) ?? [] : [];
            $tree = array_values(new NodeTraverser(new NameResolver())->traverse($tree));
        } catch (\PhpParser\Error) {
            $tree = [];
        }

        return $this->files[$file] = [$code, $tree];
    }
}
