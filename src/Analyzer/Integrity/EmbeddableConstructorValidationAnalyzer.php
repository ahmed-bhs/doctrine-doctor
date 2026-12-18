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
use AhmedBhs\DoctrineDoctor\Analyzer\Concern\ShortClassNameTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\MappingHelper;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * An embeddable whose constructor rejects invalid values (`throw`, `Assert::`, `assert()`). Doctrine builds embeddables
 * without calling the constructor when it loads them, so a row written by a migration, native SQL or an older version
 * of the code comes back as a value object the constructor would have refused.
 */
class EmbeddableConstructorValidationAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;
    use ShortClassNameTrait;

    private const string VALIDATION = '/\bthrow\b|\bAssert(?:ion)?::|\bassert\s*\(/i';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
    ) {
    }

    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(function () {
            try {
                $allMetadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
            } catch (\Throwable $exception) {
                CaughtExceptions::record($exception);
                return;
            }

            // getAllMetadata() lists entities only: the embeddables are found through the entities that hold them.
            $embeddables = [];
            foreach ($allMetadata as $metadata) {
                foreach ($metadata->embeddedClasses as $embedded) {
                    $class = MappingHelper::getString($embedded, 'class');
                    if (null !== $class && class_exists($class)) {
                        $embeddables[$class] = true;
                    }
                }
            }

            foreach (array_keys($embeddables) as $class) {
                $constructor = new \ReflectionClass($class)->getConstructor();
                if (null !== $constructor && $this->validates($constructor)) {
                    yield $this->createIssue($class);
                }
            }
        });
    }

    public function getName(): string
    {
        return 'Embeddable Constructor Validation Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects embeddables that validate in their constructor, which Doctrine does not call when it loads them';
    }

    private function validates(\ReflectionMethod $constructor): bool
    {
        $file = $constructor->getFileName();
        $start = $constructor->getStartLine();
        $end = $constructor->getEndLine();
        if (false === $file || false === $start || false === $end || !is_readable($file)) {
            return false;
        }

        $lines = \array_slice(file($file) ?: [], $start - 1, $end - $start + 1);
        // Comments may mention "throw" without doing it.
        $code = (string) preg_replace(['#/\*.*?\*/#s', '#(?://|\#(?!\[)).*$#m'], '', implode('', $lines));

        return 1 === preg_match(self::VALIDATION, $code);
    }

    private function createIssue(string $class): IntegrityIssue
    {
        $short = $this->shortClassName($class);

        return new IntegrityIssue(new IssueData(
            type: IssueType::EMBEDDABLE_CONSTRUCTOR_VALIDATION->value,
            title: sprintf('Embeddable Validated Only in Its Constructor: %s', $short),
            description: sprintf(
                'The constructor of <code>%s</code> rejects invalid values, but Doctrine does not call it when it loads the embeddable from the database. '
                . 'A row written by a migration, native SQL or an older version of the code comes back as a <code>%s</code> the constructor would have refused.',
                htmlspecialchars($short, ENT_QUOTES),
                htmlspecialchars($short, ENT_QUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/embeddable_constructor_validation',
                context: ['embeddable' => $class],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'Validate the value when Doctrine loads it, too',
                    tags: ['integrity', 'embeddable', 'value-object'],
                ),
            ),
        )->toArray());
    }
}
