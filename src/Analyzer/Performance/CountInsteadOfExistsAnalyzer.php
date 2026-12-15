<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Performance;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\MetadataAnalyzerTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\ProjectSourceScanner;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\NodeFinder;

/**
 * Detects a count compared with zero to know whether a row exists:
 * `$repository->count(['email' => $email]) > 0`, or a `COUNT()` query read with
 * getSingleScalarResult() and compared with 0. The database counts every
 * matching row when the first one answers the question.
 *
 * Only a repository count() with criteria is taken: a Collection or Countable
 * count() has no argument. Comparisons with another number need the count.
 */
class CountInsteadOfExistsAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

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
                    foreach ($finder->find((array) $method->stmts, static fn (Node $node): bool => $node instanceof BinaryOp) as $comparison) {
                        if ($comparison instanceof BinaryOp && $this->isExistenceTest($comparison)) {
                            yield $this->createIssue($class, $method, $comparison, $file);
                        }
                    }
                }
            }
        });
    }

    public function getName(): string
    {
        return 'Count Instead Of Exists Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects a count compared with zero where fetching one row would answer whether any exists';
    }

    /**
     * `count > 0`, `count >= 1`, `count != 0`, `count == 0`, `count < 1` and the same with the sides swapped.
     */
    private function isExistenceTest(BinaryOp $comparison): bool
    {
        $tests = [
            'Expr_BinaryOp_Greater'        => [0, null],
            'Expr_BinaryOp_GreaterOrEqual' => [1, null],
            'Expr_BinaryOp_Smaller'        => [1, 0],
            'Expr_BinaryOp_SmallerOrEqual' => [0, 1],
            'Expr_BinaryOp_NotIdentical'   => [0, 0],
            'Expr_BinaryOp_NotEqual'       => [0, 0],
            'Expr_BinaryOp_Identical'      => [0, 0],
            'Expr_BinaryOp_Equal'          => [0, 0],
        ];

        if (!isset($tests[$comparison->getType()])) {
            return false;
        }

        [$right, $left] = $tests[$comparison->getType()];

        return ($this->isInt($comparison->right, $right) && $this->isCount($comparison->left))
            || (null !== $left && $this->isInt($comparison->left, $left) && $this->isCount($comparison->right));
    }

    private function isInt(Node\Expr $expr, int $value): bool
    {
        return $expr instanceof Node\Scalar\Int_ && $value === $expr->value;
    }

    private function isCount(Node\Expr $expr): bool
    {
        while ($expr instanceof Node\Expr\Cast\Int_) {
            $expr = $expr->expr;
        }

        if (!$expr instanceof Node\Expr\MethodCall || !$expr->name instanceof Node\Identifier) {
            return false;
        }

        $name = strtolower($expr->name->toString());

        // EntityRepository::count() takes criteria; Collection and Countable count() take none.
        if ('count' === $name) {
            return [] !== $expr->args;
        }

        return 'getsinglescalarresult' === $name && $this->selectsCount($expr->var);
    }

    /**
     * Whether the query chain has a select('COUNT(...)').
     */
    private function selectsCount(Node\Expr $expr): bool
    {
        while ($expr instanceof Node\Expr\MethodCall) {
            if ($expr->name instanceof Node\Identifier && in_array(strtolower($expr->name->toString()), ['select', 'addselect'], true)) {
                foreach ($expr->args as $argument) {
                    if ($argument instanceof Node\Arg && $argument->value instanceof Node\Scalar\String_
                        && 1 === preg_match('/^\s*COUNT\s*\(/i', $argument->value->value)) {
                        return true;
                    }
                }
            }

            $expr = $expr->var;
        }

        return false;
    }

    private function createIssue(Node\Stmt\Class_ $class, Node\Stmt\ClassMethod $method, Node $comparison, string $file): PerformanceIssue
    {
        $shortName  = substr((string) strrchr('\\' . $class->namespacedName, '\\'), 1);
        $methodName = $method->name->toString();

        $issueData = new IssueData(
            type: IssueType::COUNT_INSTEAD_OF_EXISTS->value,
            title: sprintf('Count Instead of Exists: %s::%s()', $shortName, $methodName),
            description: DescriptionHighlighter::highlight(
                '{method}() compares a count with zero to know whether a row exists. The database counts every matching row, '
                . 'when the first one found answers the question.',
                ['method' => $shortName . '::' . $methodName],
            ),
            severity: Severity::info(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/count_instead_of_exists',
                context: [],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: Severity::info(),
                    title: 'Stop at the first matching row',
                    tags: ['performance', 'count', 'exists'],
                ),
            ),
            queries: [],
        );

        /** @var PerformanceIssue $issue */
        $issue = $this->issueFactory->createFromArray($issueData->toArray() + ['file' => $file, 'line' => $comparison->getStartLine()]);

        return $issue;
    }
}
