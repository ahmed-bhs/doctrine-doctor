<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Integrity;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\MetadataAnalyzerTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\ProjectSourceScanner;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * QueryBuilder::where() and having() replace the conditions set before them: a filter written
 * earlier on the same builder is silently dropped. Only what certainly runs in order is followed:
 * one call chain, and the statements of one block. A builder reassigned or reset starts over,
 * and a condition set in a branch (if, loop) is not followed.
 */
class QueryBuilderConditionReplacedAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    /** The call that replaces, and the calls that set a condition, by clause. */
    private const array CLAUSES = [
        'where'  => ['where', 'andwhere', 'orwhere'],
        'having' => ['having', 'andhaving', 'orhaving'],
    ];

    private const array RESETS = ['createquerybuilder', 'resetdqlpart', 'resetdqlparts'];

    public function __construct(
        private readonly ProjectSourceScanner $projectSourceScanner,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly IssueFactoryInterface $issueFactory,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(function () {
            $finder = new NodeFinder();
            foreach ($this->projectSourceScanner->classes() as ['file' => $file, 'class' => $class]) {
                foreach ($class->getMethods() as $method) {
                    $blocks = [(array) $method->stmts];
                    foreach ($finder->findInstanceOf((array) $method->stmts, Node\Stmt::class) as $block) {
                        $statements = $block->getSubNodeNames();
                        if (in_array('stmts', $statements, true) && is_array($block->stmts ?? null)) {
                            $blocks[] = $block->stmts;
                        }
                    }

                    foreach ($blocks as $statements) {
                        foreach ($this->replacementsIn($statements) as [$replacing, $replaced]) {
                            yield $this->createIssue($class, $method, $replacing, $replaced, $file);
                        }
                    }
                }
            }
        });
    }

    public function getName(): string
    {
        return 'QueryBuilder Condition Replaced Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects a QueryBuilder where() or having() that drops a condition set before it on the same builder';
    }

    /**
     * @param array<Node\Stmt> $statements one block, in order
     * @return list<array{Expr\MethodCall, Expr\MethodCall}> the replacing call and the call whose condition it drops
     */
    private function replacementsIn(array $statements): array
    {
        $found = [];
        /** @var array<string, array<string, Expr\MethodCall>> $lastCondition by builder variable, then clause */
        $lastCondition = [];

        foreach ($statements as $statement) {
            $expr = match (true) {
                $statement instanceof Node\Stmt\Expression, $statement instanceof Node\Stmt\Return_ => $statement->expr,
                default => null,
            };

            if (null === $expr) {
                // A branch or a loop: what it sets is not certain, start over.
                $lastCondition = [];
                continue;
            }

            $builder = null;
            if ($expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
                $builder = $expr->var->name;
                $lastCondition[$builder] = [];
                $expr = $expr->expr;
            }

            $calls = $this->chain($expr);
            if ([] === $calls) {
                continue;
            }

            $builder ??= $this->builderVariable($calls[0]);
            $conditions = $this->follow($calls, null === $builder ? [] : ($lastCondition[$builder] ?? []), $found);

            if (null !== $builder) {
                $lastCondition[$builder] = $conditions;
            }
        }

        return $found;
    }

    /**
     * The variable a chain starts from, when it is a builder held in a local variable.
     */
    private function builderVariable(Expr\MethodCall $firstCall): ?string
    {
        $root = $firstCall->var;
        while ($root instanceof Expr\MethodCall) {
            $root = $root->var;
        }

        return $root instanceof Expr\Variable && is_string($root->name) && 'this' !== $root->name ? $root->name : null;
    }

    /**
     * Applies the calls of a chain to the last condition of each clause, recording the replacements.
     *
     * @param list<Expr\MethodCall> $calls
     * @param array<string, Expr\MethodCall> $conditions
     * @param list<array{Expr\MethodCall, Expr\MethodCall}> $found
     * @return array<string, Expr\MethodCall>
     */
    private function follow(array $calls, array $conditions, array &$found): array
    {
        foreach ($calls as $call) {
            $name = strtolower($call->name instanceof Node\Identifier ? $call->name->toString() : '');
            if (in_array($name, self::RESETS, true)) {
                $conditions = [];
                continue;
            }
            foreach (self::CLAUSES as $clause => $setters) {
                if ($name === $clause && isset($conditions[$clause])) {
                    $found[] = [$call, $conditions[$clause]];
                }
                if (in_array($name, $setters, true)) {
                    $conditions[$clause] = $call;
                }
            }
        }

        return $conditions;
    }

    /**
     * The method calls of a fluent chain, first call first.
     *
     * @return list<Expr\MethodCall>
     */
    private function chain(Expr $expr): array
    {
        $calls = [];
        while ($expr instanceof Expr\MethodCall) {
            if ($expr->name instanceof Node\Identifier) {
                array_unshift($calls, $expr);
            }
            $expr = $expr->var;
        }

        return $calls;
    }

    private function conditionOf(Expr\MethodCall $call): string
    {
        $argument = $call->args[0] ?? null;

        return $argument instanceof Node\Arg && $argument->value instanceof Node\Scalar\String_
            ? $argument->value->value
            : sprintf('the condition of line %d', $call->name->getStartLine());
    }

    private function createIssue(Node\Stmt\Class_ $class, Node\Stmt\ClassMethod $method, Expr\MethodCall $replacing, Expr\MethodCall $replaced, string $file): IntegrityIssue
    {
        $shortName  = substr((string) strrchr('\\' . $class->namespacedName, '\\'), 1);
        $methodName = $method->name->toString();
        $clause     = strtolower($replacing->name instanceof Node\Identifier ? $replacing->name->toString() : '');
        $dropped    = $this->conditionOf($replaced);

        $issueData = new IssueData(
            type: IssueType::QUERY_BUILDER_CONDITION_REPLACED->value,
            title: sprintf('Condition Replaced: %s::%s() drops %s', $shortName, $methodName, $dropped),
            description: DescriptionHighlighter::highlight(
                '{call}() on line {line} replaces the conditions set before it: {dropped} is not applied, the query returns rows it was meant to exclude.',
                ['call' => $clause, 'line' => (string) $replacing->name->getStartLine(), 'dropped' => $dropped],
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/query_builder_condition_replaced',
                context: ['clause' => $clause],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'Add the condition instead of replacing it',
                    tags: ['integrity', 'query-builder', $clause],
                ),
            ),
            queries: [],
        );

        /** @var IntegrityIssue $issue */
        $issue = $this->issueFactory->createFromArray($issueData->toArray() + ['file' => $file, 'line' => $replacing->name->getStartLine()]);

        return $issue;
    }
}
