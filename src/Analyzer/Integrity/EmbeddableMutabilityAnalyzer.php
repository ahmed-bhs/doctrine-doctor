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
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use ReflectionClass;
use ReflectionMethod;
use Webmozart\Assert\Assert;

/**
 * Detects Doctrine Embeddables that are not immutable.
 * Embeddables should be implemented as immutable Value Objects because:
 * - Value Objects represent concepts without identity
 * - Immutability prevents unexpected side effects
 * - Enables safe sharing between multiple entities
 * - Simplifies reasoning about state changes
 * - Aligns with Domain-Driven Design principles
 * This analyzer detects:
 * - Public setter methods (setXxx)
 * - Non-readonly properties (PHP 8.1+)
 * - Public mutable properties
 * - Methods that modify internal state
 * Immutable embeddables should:
 * - Initialize all properties in constructor
 * - Have no setter methods
 * - Use readonly properties (PHP 8.1+) or private properties
 * - Return new instances when "changing" values
 */
class EmbeddableMutabilityAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly IssueFactoryInterface $issueFactory,
        private readonly SuggestionFactoryInterface $suggestionFactory,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () {
                $classMetadataFactory = $this->entityManager->getMetadataFactory();

                foreach ($classMetadataFactory->getAllMetadata() as $classMetadatum) {
                    // Only analyze embeddables
                    if (!$classMetadatum->isEmbeddedClass) {
                        continue;
                    }

                    $entityIssues = $this->analyzeEmbeddable($classMetadatum);

                    foreach ($entityIssues as $entityIssue) {
                        yield $entityIssue;
                    }
                }
            },
        );
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     * @return array<\AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyzeEmbeddable(ClassMetadata $classMetadata): array
    {
        $className       = $classMetadata->getName();
        Assert::classExists($className);
        $reflectionClass = new ReflectionClass($className);

        $mutabilityIssues = $this->detectMutabilityIssues($reflectionClass);

        if ($this->hasMutabilityIssues($mutabilityIssues)) {
            return [$this->createMutabilityIssue($classMetadata, $mutabilityIssues)];
        }

        return [];
    }

    /**
     * Detect all mutability issues in an embeddable class.
     * @return array<string, array<string>>
     */
    private function detectMutabilityIssues(ReflectionClass $reflectionClass): array
    {
        return [
            'setters'                => $this->detectSetterMethods($reflectionClass),
            'publicProperties'       => $this->detectPublicProperties($reflectionClass),
            'nonReadonlyProperties'  => $this->detectNonReadonlyProperties($reflectionClass),
        ];
    }

    /**
     * Detect setter methods in the class.
     * @return array<string>
     */
    private function detectSetterMethods(ReflectionClass $reflectionClass): array
    {
        $setters = [];

        foreach ($reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC) as $reflectionMethod) {
            if ($this->isSetterMethod($reflectionMethod)) {
                $setters[] = $reflectionMethod->getName();
            }
        }

        return $setters;
    }

    /**
     * Detect public properties in the class.
     * @return array<string>
     */
    private function detectPublicProperties(ReflectionClass $reflectionClass): array
    {
        $publicProperties = [];

        foreach ($reflectionClass->getProperties() as $reflectionProperty) {
            if ($reflectionProperty->isStatic()) {
                continue;
            }

            if ($reflectionProperty->isPublic()) {
                $publicProperties[] = $reflectionProperty->getName();
            }
        }

        return $publicProperties;
    }

    /**
     * Detect non-readonly properties (PHP 8.1+).
     * @return array<string>
     */
    private function detectNonReadonlyProperties(ReflectionClass $reflectionClass): array
    {
        $nonReadonlyProperties = [];

        foreach ($reflectionClass->getProperties() as $reflectionProperty) {
            if ($reflectionProperty->isStatic()) {
                continue;
            }

            if ($reflectionProperty->isPublic()) {
                continue;
            }

            if (!$reflectionProperty->isReadOnly()) {
                $nonReadonlyProperties[] = $reflectionProperty->getName();
            }
        }

        return $nonReadonlyProperties;
    }

    /**
     * Check if any mutability issues were detected.
     * @param array<string, array<string>> $mutabilityIssues
     */
    private function hasMutabilityIssues(array $mutabilityIssues): bool
    {
        return [] !== $mutabilityIssues['setters']
            || [] !== $mutabilityIssues['publicProperties']
            || [] !== $mutabilityIssues['nonReadonlyProperties'];
    }

    private function isSetterMethod(ReflectionMethod $reflectionMethod): bool
    {
        $methodName = $reflectionMethod->getName();

        // Check if method starts with 'set'
        if (!str_starts_with($methodName, 'set')) {
            return false;
        }

        // Must have at least one parameter
        if ($reflectionMethod->getNumberOfParameters() < 1) {
            return false;
        }

        // Exclude __set magic method
        return '__set' !== $methodName;
    }

    /**
     * @param array<string, array<string>> $mutabilityIssues
     */
    private function createMutabilityIssue(
        ClassMetadata $classMetadata,
        array $mutabilityIssues,
    ): IssueInterface {
        $className      = $classMetadata->getName();
        $lastBackslashPos = strrpos($className, '\\');
        $shortClassName = substr($className, false !== $lastBackslashPos ? $lastBackslashPos + 1 : 0);

        $issueDetails = [];

        if ([] !== $mutabilityIssues['setters']) {
            $issueDetails[] = sprintf(
                'Setter methods found: %s',
                implode(', ', array_map(DescriptionHighlighter::code(...), $mutabilityIssues['setters'])),
            );
        }

        if ([] !== $mutabilityIssues['publicProperties']) {
            $issueDetails[] = sprintf(
                'Public mutable properties: %s',
                implode(', ', array_map(static fn (string $property): string => DescriptionHighlighter::code('$' . $property), $mutabilityIssues['publicProperties'])),
            );
        }

        if ([] !== $mutabilityIssues['nonReadonlyProperties']) {
            $issueDetails[] = sprintf(
                'Non-readonly properties: %s (consider using readonly keyword in PHP 8.1+)',
                implode(', ', array_map(static fn (string $property): string => DescriptionHighlighter::code('$' . $property), $mutabilityIssues['nonReadonlyProperties'])),
            );
        }

        $description = sprintf(
            'Embeddable <code>%s</code> is mutable (%s). ' .
            'Changing it in place affects every entity that shares the instance, and Doctrine may not detect the change.',
            htmlspecialchars($shortClassName, ENT_QUOTES),
            implode('; ', $issueDetails),
        );

        return $this->issueFactory->createFromArray([
            'type' => IssueType::EMBEDDABLE_MUTABILITY->value,
            'title'       => sprintf('Mutable Embeddable: %s', $shortClassName),
            'description' => $description,
            'severity'    => 'warning',
            'category'    => 'integrity',
            'suggestion'  => $this->createImmutabilitySuggestion($shortClassName, $mutabilityIssues),
            'backtrace'   => [
                'embeddable'        => $className,
                'mutability_issues' => $mutabilityIssues,
            ],
            'entity'      => $className,
        ]);
    }

    /**
     * @param array<string, array<string>> $mutabilityIssues
     */
    private function createImmutabilitySuggestion(
        string $className,
        array $mutabilityIssues,
    ): SuggestionInterface {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/embeddable_mutability',
            context: [
                'embeddable_class'  => $className,
                'mutability_issues' => $mutabilityIssues,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::warning(),
                title: sprintf('Make %s Immutable', $className),
                tags: ['embeddable', 'immutability', 'value-object', 'ddd'],
            ),
        );
    }
}
