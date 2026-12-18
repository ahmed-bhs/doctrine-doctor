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
use PhpParser\NodeFinder;

/**
 * flush() on each turn of a loop, in a method that never calls clear() or detach(): every flush
 * computes the change set of all the entities loaded since the start, so each turn is slower than
 * the one before and memory only grows. Seen in the source, so it covers commands and workers
 * that no profiled request runs. A flush under an "every N rows" condition is a batch: left alone.
 */
class FlushInLoopCodeAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    private const array LOOPS = ['Stmt_Foreach', 'Stmt_For', 'Stmt_While', 'Stmt_Do'];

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
                    $stmts = (array) $method->stmts;
                    if ([] !== $this->calls($finder, $stmts, ['clear', 'detach'])) {
                        continue;
                    }
                    $flush = $this->unbatchedFlushInLoop($finder, $stmts);
                    if (null !== $flush) {
                        yield $this->createIssue($class, $method, $flush, $file);
                    }
                }
            }
        });
    }

    public function getName(): string
    {
        return 'Flush In Loop (Code) Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects flush() on each turn of a loop in a method that never clears the EntityManager';
    }

    /**
     * @param array<Node> $nodes
     * @param list<string> $names
     * @return list<Node\Expr\MethodCall>
     */
    private function calls(NodeFinder $finder, array $nodes, array $names): array
    {
        /** @var list<Node\Expr\MethodCall> $calls */
        $calls = $finder->find($nodes, static fn (Node $node): bool => $node instanceof Node\Expr\MethodCall
            && $node->name instanceof Node\Identifier && \in_array(strtolower($node->name->toString()), $names, true));

        return $calls;
    }

    /**
     * The first flush() inside a loop that does not sit under an "every N rows" (modulo) condition.
     *
     * @param array<Node> $stmts
     */
    private function unbatchedFlushInLoop(NodeFinder $finder, array $stmts): ?Node\Expr\MethodCall
    {
        $loops = $finder->find($stmts, static fn (Node $node): bool => \in_array($node->getType(), self::LOOPS, true));
        foreach ($loops as $loop) {
            $batches = $finder->find([$loop], static fn (Node $node): bool => $node instanceof Node\Stmt\If_
                && null !== $finder->findFirstInstanceOf([$node->cond], Node\Expr\BinaryOp\Mod::class));
            $batched = $this->calls($finder, $batches, ['flush']);
            foreach ($this->calls($finder, [$loop], ['flush']) as $flush) {
                if (!\in_array($flush, $batched, true)) {
                    return $flush;
                }
            }
        }

        return null;
    }

    private function createIssue(Node\Stmt\Class_ $class, Node\Stmt\ClassMethod $method, Node\Expr\MethodCall $flush, string $file): PerformanceIssue
    {
        $shortName = substr((string) strrchr('\\' . $class->namespacedName, '\\'), 1);
        $parent    = $class->extends?->getLast() ?? '';
        // A command walks a whole table, a request handles what one user sent.
        $severity  = str_ends_with($shortName, 'Command') || str_ends_with($parent, 'Command') ? Severity::warning() : Severity::info();

        $issueData = new IssueData(
            type: IssueType::FLUSH_IN_LOOP_CODE->value,
            title: sprintf('flush() in a Loop Without clear(): %s::%s()', $shortName, $method->name->toString()),
            description: DescriptionHighlighter::highlight(
                '{method} calls flush() on each turn of a loop and never clears the EntityManager. Each flush computes the change set of every entity loaded since the start: each turn is slower than the one before, and memory only grows.',
                ['method' => $shortName . '::' . $method->name->toString() . '()'],
            ),
            severity: $severity,
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Performance/flush_in_loop_code',
                context: [],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::performance(),
                    severity: $severity,
                    title: 'Clear the EntityManager as the loop goes',
                    tags: ['performance', 'flush', 'memory', 'batch'],
                ),
            ),
            queries: [],
        );

        /** @var PerformanceIssue $issue */
        $issue = $this->issueFactory->createFromArray($issueData->toArray() + ['file' => $file, 'line' => $flush->getStartLine()]);

        return $issue;
    }
}
