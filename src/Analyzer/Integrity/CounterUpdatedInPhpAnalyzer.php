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
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\MappingHelper;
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
use Doctrine\ORM\EntityManagerInterface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/**
 * $account->setLoginFailure($account->getLoginFailure() + 1) then flush(): the value is read,
 * changed in PHP and written back. Two requests that run it at the same time read the same value,
 * and one change is lost. A method that takes a lock is left alone.
 */
class CounterUpdatedInPhpAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    private const array NUMERIC_TYPES = ['integer', 'smallint', 'bigint', 'decimal', 'float'];

    private const array LOOPS = ['Stmt_Foreach', 'Stmt_For', 'Stmt_While', 'Stmt_Do'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProjectSourceScanner $projectSourceScanner,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly IssueFactoryInterface $issueFactory,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(function () {
            $counters = $this->numericFieldsBySetter();
            if ([] === $counters) {
                return;
            }

            $finder = new NodeFinder();
            foreach ($this->projectSourceScanner->classes() as ['file' => $file, 'class' => $class]) {
                foreach ($class->getMethods() as $method) {
                    if ($this->takesALock($finder, $method)) {
                        continue;
                    }
                    $loops = $finder->find((array) $method->stmts, static fn (Node $node): bool => \in_array($node->getType(), self::LOOPS, true));
                    foreach ($finder->findInstanceOf((array) $method->stmts, Expr\MethodCall::class) as $call) {
                        $counter = $this->counterWrittenBack($call, $counters);
                        if (null !== $counter) {
                            $inLoop = array_any($loops, static fn (Node $loop): bool => null !== $finder->findFirst($loop, static fn (Node $node): bool => $node === $call));
                            yield $this->createIssue($class, $method, $call, $counter + ['in_loop' => $inLoop], $file);
                        }
                    }
                }
            }
        });
    }

    public function getName(): string
    {
        return 'Counter Updated In PHP Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects a numeric entity field read, changed in PHP and written back without a lock';
    }

    /**
     * @return array<string, array{entity: string, field: string}> by lowercase setter name
     */
    private function numericFieldsBySetter(): array
    {
        $counters = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->fieldMappings as $field => $mapping) {
                if (\in_array(MappingHelper::getString($mapping, 'type'), self::NUMERIC_TYPES, true) && !$metadata->isIdentifier($field)) {
                    $counters['set' . strtolower($field)] ??= ['entity' => $metadata->getName(), 'field' => $field];
                }
            }
        }

        return $counters;
    }

    private function takesALock(NodeFinder $finder, Node\Stmt\ClassMethod $method): bool
    {
        return null !== $finder->findFirst((array) $method->stmts, static fn (Node $node): bool => ($node instanceof Expr\ClassConstFetch
                && $node->class instanceof Node\Name && 'LockMode' === $node->class->getLast())
            || ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && 'lock' === strtolower($node->name->toString())));
    }

    /**
     * The counter a setter call writes back from its own getter: set{Field}($same->get{Field}() + or - something).
     *
     * @param array<string, array{entity: string, field: string}> $counters
     * @return array{entity: string, field: string, change: Expr\BinaryOp}|null
     */
    private function counterWrittenBack(Expr\MethodCall $call, array $counters): ?array
    {
        if (!$call->name instanceof Node\Identifier) {
            return null;
        }
        $counter = $counters[strtolower($call->name->toString())] ?? null;
        $argument = $call->args[0] ?? null;
        if (null === $counter || !$argument instanceof Node\Arg
            || !$argument->value instanceof Expr\BinaryOp || !\in_array($argument->value->getOperatorSigil(), ['+', '-'], true)) {
            return null;
        }

        $printer = new Standard();
        $getter = 'get' . strtolower($counter['field']);
        foreach ([$argument->value->left, $argument->value->right] as $operand) {
            if ($operand instanceof Expr\MethodCall && $operand->name instanceof Node\Identifier
                && $getter === strtolower($operand->name->toString())
                && $printer->prettyPrintExpr($operand->var) === $printer->prettyPrintExpr($call->var)) {
                return $counter + ['change' => $argument->value];
            }
        }

        return null;
    }

    /**
     * @param array{entity: string, field: string, change: Expr\BinaryOp, in_loop: bool} $counter
     */
    private function createIssue(Node\Stmt\Class_ $class, Node\Stmt\ClassMethod $method, Expr\MethodCall $call, array $counter, string $file): IntegrityIssue
    {
        $shortName = substr((string) strrchr('\\' . $class->namespacedName, '\\'), 1);
        $entity    = substr((string) strrchr('\\' . $counter['entity'], '\\'), 1);
        $field     = $counter['field'];
        $change    = $counter['change'];
        $printer   = new Standard();
        $operator  = $change->getOperatorSigil();
        $amount    = $change->right instanceof Node\Scalar ? $printer->prettyPrintExpr($change->right) : ':delta';

        $issueData = new IssueData(
            type: IssueType::COUNTER_UPDATED_IN_PHP->value,
            title: sprintf('Counter Updated in PHP: %s::$%s in %s::%s()', $entity, $field, $shortName, $method->name->toString()),
            description: DescriptionHighlighter::highlight(
                '{code} reads {field}, changes it in PHP and writes it back. Two requests that run it at the same time read the same value: one change is lost.',
                ['code' => $printer->prettyPrintExpr($call), 'field' => $entity . '::$' . $field],
            ) . ($counter['in_loop'] ? ' It runs for each row of a loop: one UPDATE with the loop\'s condition in its WHERE changes them all at once.' : ''),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/counter_updated_in_php',
                context: ['entity' => $entity, 'field' => $field, 'operator' => $operator, 'amount' => $amount, 'in_loop' => $counter['in_loop']],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'Let the database change the counter',
                    tags: ['integrity', 'concurrency', 'lost-update'],
                ),
            ),
            queries: [],
        );

        /** @var IntegrityIssue $issue */
        $issue = $this->issueFactory->createFromArray($issueData->toArray() + ['file' => $file, 'line' => $call->getStartLine()]);

        return $issue;
    }
}
