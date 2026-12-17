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
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds the statements that build a query, from the line that runs it. The variable holding the query is followed
 * to where it is created, into the methods that create or receive it, whatever their class, and back to the callers
 * when the method received it as an argument.
 *
 * @phpstan-type Frame array{file: string, line: int, method: ?string, call: ?string, app: bool}
 * @phpstan-type Range array{frame: int, file: string, start: int, end: int}
 */
final class QueryOrigin
{
    /** Calls whose first argument is the query text. */
    private const string TAKES_QUERY = '/^(?:create(?:Native)?Query|prepare|query|execute\w*|fetch\w+|iterate\w+)$/i';

    /** @var list<Range> */
    private array $ranges = [];

    /** @var array<string, true> */
    private array $visited = [];

    private int $frame = 0;

    private readonly NodeFinder $finder;

    private readonly DeclarationFinder $classes;

    public function __construct(
        private readonly SourceFiles $files,
    ) {
        $this->finder = new NodeFinder();
        $this->classes = new DeclarationFinder($files);
    }

    /**
     * @param array<int, Frame> $frames
     * @return list<Range> "frame" is the level of the trace the statement belongs to
     */
    public function find(array $frames, int $index): array
    {
        $this->ranges = [];
        $this->visited = [];
        $this->frame = $index;

        $frame = $frames[$index];
        $call = $this->callAt($frame['file'], $frame['line'], $frame['call']);
        if (!$call instanceof Node) {
            return [];
        }

        $this->add($frame['file'], $call->getStartLine(), $frame['line']);
        $received = $this->followExpression($frame['file'], $frame['line'], $call);

        // The query is an argument of this method: its caller built it.
        while ([] !== $received) {
            $function = $this->files->functionsAround($frame['file'], $frame['line'])[0] ?? null;
            $frame = $frames[++$index] ?? null;
            if (null === $frame || !$frame['app'] || !$function instanceof Stmt\ClassMethod || 0 !== strcasecmp((string) $frame['call'], $function->name->toString())) {
                break;
            }

            $this->frame = $index;
            $call = $this->callAt($frame['file'], $frame['line'], $frame['call']);
            $arguments = $call instanceof Node ? $this->argumentsFor($call, $function, $received) : [];
            $received = [];
            foreach ($arguments as $argument) {
                $this->add($frame['file'], $argument->getStartLine(), $argument->getEndLine());
                $received += $this->followExpression($frame['file'], $frame['line'], $argument);
            }
        }

        return $this->ranges;
    }

    public function callAt(string $file, int $line, ?string $call): Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|null
    {
        // A Doctrine magic finder reaches the trace as __call: findOneByToken() is the call written.
        $magic = \in_array(strtolower((string) $call), ['__call', '__callstatic'], true);
        $node = $this->finder->findFirst($this->files->tree($file), fn (Node $node): bool => $this->isCall($node)
            && $node->name instanceof Node\Identifier
            && $line === $node->name->getStartLine()
            && ($magic ? 1 === preg_match('/^(?:findBy|findOneBy|countBy)\w/i', $node->name->toString()) : 0 === strcasecmp((string) $call, $node->name->toString())));

        return $this->isCall($node) ? $node : null;
    }

    /**
     * A function such as count() that loads a collection.
     */
    public function functionCallAt(string $file, int $line, ?string $function): ?Expr\FuncCall
    {
        $node = $this->finder->findFirst($this->files->tree($file), static fn (Node $node): bool => $node instanceof Expr\FuncCall
            && $node->name instanceof Node\Name
            && $line === $node->name->getStartLine()
            && 0 === strcasecmp((string) $function, $node->name->getLast()));

        return $node instanceof Expr\FuncCall ? $node : null;
    }

    /**
     * @phpstan-assert-if-true Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $node
     */
    private function isCall(?Node $node): bool
    {
        return $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall;
    }

    private function add(string $file, int $start, int $end): void
    {
        $this->ranges[] = ['frame' => $this->frame, 'file' => $file, 'start' => $start, 'end' => $end];
    }

    /**
     * @return array<string, true> arguments of the enclosing method the query comes from
     */
    private function followExpression(string $file, int $line, Node $expression): array
    {
        [$variables, $calls] = $this->sources($expression);
        $variables += $this->subqueries($expression);
        $this->followCreators($file, $line, $calls);

        foreach ($this->files->functionsAround($file, $line) as $function) {
            $variables = $this->follow($file, $function, $variables, $line);
            $outer = match (true) {
                $function instanceof Expr\ArrowFunction => $variables,
                $function instanceof Expr\Closure => array_intersect_key($variables, array_flip(array_map(fn (Node\ClosureUse $use): string => (string) $this->variableName($use->var), $function->uses))),
                default => array_intersect_key($variables, array_flip($this->parameterNames($function))),
            };
            if ($function instanceof Stmt\ClassMethod || $function instanceof Stmt\Function_ || [] === $outer) {
                return $function instanceof Stmt\ClassMethod ? $outer : [];
            }
            $variables = $outer;
        }

        return [];
    }

    /**
     * Records the statements of a function that build the query held by these variables.
     *
     * @param array<string, true> $variables
     * @return array<string, true> these variables and the ones they come from
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function follow(string $file, Node\FunctionLike $function, array $variables, int $until): array
    {
        $statements = $this->finder->find((array) $function->getStmts(), static fn (Node $node): bool => ($node instanceof Stmt\Expression || $node instanceof Stmt\Return_) && $node->getStartLine() <= $until);

        // A variable assigned again holds another query: what came before is not this one.
        $assignedAgain = [];
        foreach ((array) $function->getStmts() as $statement) {
            $assign = $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Assign ? $statement->expr : null;
            $name = $this->variableName($assign?->var);
            if (null !== $name && $statement->getStartLine() <= $until && $name !== $this->rootVariable($assign?->expr)) {
                $assignedAgain[$name] = $statement->getStartLine();
            }
        }

        // A variable found late can come from one assigned earlier: read again until nothing new shows up.
        $recorded = [];
        do {
            $known = \count($variables);
            foreach ($statements as $key => $statement) {
                $expression = $statement instanceof Stmt\Expression || $statement instanceof Stmt\Return_ ? $statement->expr : null;
                $assigned = $expression instanceof Expr\Assign || $expression instanceof Expr\AssignOp ? $expression : null;
                $target = null !== $assigned ? $this->variableName($assigned->var) : $this->rootVariable($expression);
                $live = array_filter($variables, static fn (string $name): bool => $statement->getStartLine() >= ($assignedAgain[$name] ?? 0), ARRAY_FILTER_USE_KEY);
                $builds = null !== $target && isset($live[$target]);
                $passed = $this->followReceivers($file, $statement, $live);

                if (!$builds && !$passed) {
                    continue;
                }

                if (!isset($recorded[$key])) {
                    $recorded[$key] = true;
                    $this->add($file, $statement->getStartLine(), $statement->getEndLine());
                }
                if ($builds) {
                    [$from, $calls] = $this->sources($assigned?->expr);
                    $variables += $from + $this->subqueries($statement);
                    $this->followCreators($file, $statement->getStartLine(), $calls);
                }
            }
        } while (\count($variables) > $known);

        return $variables;
    }

    /**
     * Variables a chain of calls starts from, "$qb" in $qb->getQuery()->getResult(), and the calls of that chain.
     *
     * @return array{0: array<string, true>, 1: list<Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall>}
     */
    private function sources(?Node $expression): array
    {
        $variables = [];
        $calls = [];

        while ($this->isCall($expression) || $expression instanceof Expr\PropertyFetch) {
            if ($this->isCall($expression)) {
                $calls[] = $expression;
                $argument = $expression->args[0] ?? null;
                $text = $argument instanceof Node\Arg && $expression->name instanceof Node\Identifier && 1 === preg_match(self::TAKES_QUERY, $expression->name->toString())
                    ? $this->variableName($argument->value)
                    : null;
                if (null !== $text) {
                    $variables[$text] = true;
                }
            }
            $expression = $expression instanceof Expr\StaticCall ? null : $expression->var;
        }

        $root = $this->variableName($expression);
        if (null !== $root && 'this' !== $root) {
            $variables[$root] = true;
        }

        return [$variables, $calls];
    }

    /**
     * Goes into the application methods that return the query.
     *
     * @param list<Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall> $calls
     */
    private function followCreators(string $file, int $line, array $calls): void
    {
        foreach ($calls as $call) {
            [$target, $method] = $this->classes->declaration($file, $line, $call) ?? [null, null];
            if (null === $target || !$method instanceof Stmt\ClassMethod || !$this->visit($target, $method, 'return')) {
                continue;
            }

            foreach ($this->finder->findInstanceOf((array) $method->stmts, Stmt\Return_::class) as $return) {
                $this->add($target, $return->getStartLine(), $return->getEndLine());
                [$variables, $inner] = $this->sources($return->expr);
                $variables += $this->subqueries($return);
                $this->followCreators($target, $return->getStartLine(), $inner);
                $this->follow($target, $method, $variables, $return->getEndLine());
            }
        }
    }

    /**
     * Goes into the application methods that receive the query as an argument.
     *
     * @param array<string, true> $variables
     */
    private function followReceivers(string $file, Node $statement, array $variables): bool
    {
        if ([] === $variables) {
            return false;
        }

        $passed = false;
        foreach ($this->finder->find([$statement], $this->isCall(...)) as $call) {
            if (!$this->isCall($call)) {
                continue;
            }
            foreach ($call->args as $position => $argument) {
                if (!$argument instanceof Node\Arg || !isset($variables[$this->variableName($argument->value) ?? ''])) {
                    continue;
                }

                [$target, $method] = $this->classes->declaration($file, $call->getStartLine(), $call) ?? [null, null];
                if (null === $target || !$method instanceof Stmt\ClassMethod) {
                    continue;
                }

                $passed = true;
                $parameter = $argument->name?->toString() ?? $this->parameterNames($method)[$position] ?? null;
                if (null !== $parameter && $this->visit($target, $method, $parameter)) {
                    $this->follow($target, $method, [$parameter => true], PHP_INT_MAX);
                }
            }
        }

        // "$alias = $this->addJoin($qb, 'e.type')": the line counts even when the method cannot be read.
        return $passed || array_any(
            $this->finder->findInstanceOf([$statement], Expr\MethodCall::class),
            fn (Expr\MethodCall $call): bool => 'this' === $this->variableName($call->var)
                && array_any($call->args, fn (Node $argument): bool => $argument instanceof Node\Arg && isset($variables[$this->variableName($argument->value) ?? ''])),
        );
    }

    private function visit(string $file, Stmt\ClassMethod $method, string $entry): bool
    {
        $key = $file . ':' . $method->getStartLine() . ':' . $entry;
        if (isset($this->visited[$key])) {
            return false;
        }

        return $this->visited[$key] = true;
    }

    /**
     * Builders whose text is put in this one: "$sub" in ->where('e.id IN (' . $sub->getDQL() . ')').
     *
     * @return array<string, true>
     */
    private function subqueries(Node $node): array
    {
        $variables = [];
        foreach ($this->finder->findInstanceOf([$node], Expr\MethodCall::class) as $call) {
            $name = $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '';
            $variable = \in_array($name, ['getdql', 'getsql'], true) ? $this->rootVariable($call) : null;
            if (null !== $variable && 'this' !== $variable) {
                $variables[$variable] = true;
            }
        }

        return $variables;
    }

    /**
     * Values given to these parameters by a call.
     *
     * @param array<string, true> $parameters
     * @return list<Expr>
     */
    private function argumentsFor(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call, Stmt\ClassMethod $method, array $parameters): array
    {
        $names = $this->parameterNames($method);
        $values = [];
        foreach ($call->args as $position => $argument) {
            if ($argument instanceof Node\Arg && isset($parameters[$argument->name?->toString() ?? $names[$position] ?? ''])) {
                $values[] = $argument->value;
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function parameterNames(Node\FunctionLike $function): array
    {
        return array_values(array_map(fn (Node\Param $parameter): string => (string) $this->variableName($parameter->var), $function->getParams()));
    }

    private function rootVariable(?Node $expression): ?string
    {
        while ($expression instanceof Expr\MethodCall || $expression instanceof Expr\NullsafeMethodCall) {
            $expression = $expression->var;
        }

        return $this->variableName($expression);
    }

    private function variableName(?Node $node): ?string
    {
        return $node instanceof Expr\Variable && \is_string($node->name) ? $node->name : null;
    }
}
