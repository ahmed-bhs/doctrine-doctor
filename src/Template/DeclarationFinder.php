<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Template;

use Doctrine\ORM\Mapping\Entity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds the application method a call runs, from the types declared in the code.
 */
final readonly class DeclarationFinder
{
    private NodeFinder $finder;

    public function __construct(
        private SourceFiles $files,
    ) {
        $this->finder = new NodeFinder();
    }

    /**
     * The application method a call runs: in the same class, a parent, a trait, or the class of the object it is on.
     *
     * @return array{0: string, 1: Stmt\ClassMethod}|null
     */
    public function declaration(string $file, int $line, Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call): ?array
    {
        if (!$call->name instanceof Node\Identifier) {
            return null;
        }

        $name = $call->name->toString();
        $own = $call instanceof Expr\StaticCall
            ? $call->class instanceof Node\Name && \in_array($call->class->toLowerString(), ['self', 'static'], true)
            : 'this' === $this->variableName($call->var);
        $class = $own ? $this->classAround($file, $line) : null;
        $method = $class?->getMethod($name);
        if (null !== $method) {
            return [$file, $method];
        }

        $reflection = $this->reflect($this->classOf($file, $line, $call instanceof Expr\StaticCall ? $call->class : $call->var), $name);
        $target = $reflection?->getFileName();
        if (null === $reflection || !\is_string($target) || str_contains(str_replace('\\', '/', $target), '/vendor/')) {
            return null;
        }

        $method = array_find(
            $this->files->around($target, (int) $reflection->getStartLine(), Stmt\ClassMethod::class),
            static fn (Stmt\ClassMethod $method): bool => 0 === strcasecmp($method->name->toString(), $reflection->getName()),
        );

        return null === $method ? null : [$target, $method];
    }

    private function reflect(?string $class, string $method): ?\ReflectionMethod
    {
        try {
            return null !== $class && method_exists($class, $method) ? new \ReflectionMethod($class, $method) : null;
        } catch (\Throwable) {
            // The class cannot be loaded, for example because its parent comes from a package that is not installed.
            return null;
        }
    }

    /**
     * The class of the object an expression gives, as declared by the types in the code.
     *
     * @SuppressWarnings("PHPMD.NPathComplexity")
     */
    private function classOf(string $file, int $line, Node $expression, int $depth = 0): ?string
    {
        if ($depth > 5) {
            return null;
        }

        if ($expression instanceof Node\Name) {
            return match ($expression->toLowerString()) {
                'self', 'static' => $this->classAround($file, $line)?->namespacedName?->toString(),
                'parent' => ($class = $this->classAround($file, $line)) instanceof Stmt\Class_ ? $class->extends?->toString() : null,
                default => $expression->toString(),
            };
        }

        if ($expression instanceof Expr\New_) {
            return $expression->class instanceof Node\Name ? $this->classOf($file, $line, $expression->class, $depth + 1) : null;
        }

        if ($expression instanceof Expr\Variable) {
            return 'this' === $expression->name
                ? $this->classAround($file, $line)?->namespacedName?->toString()
                : $this->classOfVariable($file, $line, (string) $this->variableName($expression), $depth);
        }

        if ($expression instanceof Expr\PropertyFetch && $expression->name instanceof Node\Identifier) {
            return $this->classOfProperty($this->classOf($file, $line, $expression->var, $depth + 1), $expression->name->toString());
        }

        if ($this->isCall($expression) && $expression->name instanceof Node\Identifier) {
            $argument = $expression->args[0] ?? null;
            if ('getrepository' === $expression->name->toLowerString() && $argument instanceof Node\Arg && $argument->value instanceof Expr\ClassConstFetch && $argument->value->class instanceof Node\Name) {
                return $this->repositoryOf($argument->value->class->toString());
            }

            $class = $this->classOf($file, $line, $expression instanceof Expr\StaticCall ? $expression->class : $expression->var, $depth + 1);
            $type = $this->reflect($class, $expression->name->toString())?->getReturnType();

            return $type instanceof \ReflectionNamedType && \in_array($type->getName(), ['self', 'static'], true) ? $class : $this->className($type);
        }

        return null;
    }

    private function classOfVariable(string $file, int $line, string $name, int $depth): ?string
    {
        foreach ($this->files->functionsAround($file, $line) as $function) {
            $assigned = array_filter(
                $this->finder->findInstanceOf((array) $function->getStmts(), Expr\Assign::class),
                fn (Expr\Assign $assign): bool => $name === $this->variableName($assign->var) && $assign->getStartLine() < $line,
            );
            if ([] !== $assigned) {
                $last = end($assigned);

                return $this->classOf($file, $last->getStartLine(), $last->expr, $depth + 1);
            }

            foreach ($function->getParams() as $parameter) {
                if ($name === $this->variableName($parameter->var)) {
                    $type = $parameter->type instanceof Node\NullableType ? $parameter->type->type : $parameter->type;

                    return $type instanceof Node\Name ? $this->classOf($file, $line, $type, $depth + 1) : null;
                }
            }
        }

        return null;
    }

    private function classOfProperty(?string $class, string $property): ?string
    {
        try {
            return null !== $class && (class_exists($class) || trait_exists($class)) && property_exists($class, $property) ? $this->className(new \ReflectionProperty($class, $property)->getType()) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function className(?\ReflectionType $type): ?string
    {
        return $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
    }

    private function repositoryOf(string $entity): ?string
    {
        try {
            $attribute = class_exists($entity) ? new \ReflectionClass($entity)->getAttributes(Entity::class)[0] ?? null : null;

            return $attribute?->newInstance()->repositoryClass;
        } catch (\Throwable) {
            return null;
        }
    }

    private function classAround(string $file, int $line): ?Stmt\ClassLike
    {
        $classes = $this->files->around($file, $line, Stmt\ClassLike::class);

        return [] === $classes ? null : end($classes);
    }

    /**
     * @phpstan-assert-if-true Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $node
     */
    private function isCall(Node $node): bool
    {
        return $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall;
    }

    private function variableName(Node $node): ?string
    {
        return $node instanceof Expr\Variable && \is_string($node->name) ? $node->name : null;
    }
}
