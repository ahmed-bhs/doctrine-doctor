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
 * A boolean column mapped as nullable has three states: true, false and NULL. Nothing in the mapping says what NULL
 * means (not answered yet, unknown, not applicable), so each reader guesses, and `if (!$x)` treats it as false.
 */
class NullableBooleanAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;
    use ShortClassNameTrait;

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

            foreach ($allMetadata as $metadata) {
                // Embedded fields are also listed, flattened, on the entities that hold them.
                if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                    continue;
                }

                foreach ($metadata->fieldMappings as $field => $mapping) {
                    if ('boolean' !== MappingHelper::getString($mapping, 'type') || true !== MappingHelper::getBool($mapping, 'nullable')) {
                        continue;
                    }
                    // An inherited field is reported on the class that declares it.
                    if (null !== MappingHelper::getString($mapping, 'inherited')) {
                        continue;
                    }

                    yield $this->createIssue($metadata->getName(), (string) $field);
                }
            }
        });
    }

    public function getName(): string
    {
        return 'Nullable Boolean Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects boolean columns mapped as nullable, a third state whose meaning the mapping does not say';
    }

    private function createIssue(string $class, string $field): IntegrityIssue
    {
        $short = $this->shortClassName($class);

        return new IntegrityIssue(new IssueData(
            type: IssueType::NULLABLE_BOOLEAN->value,
            title: sprintf('Nullable Boolean: %s::$%s', $short, $field),
            description: sprintf(
                '<code>%s::$%s</code> is a boolean that also accepts NULL, so it has three states. Nothing says what NULL means '
                . '(not answered yet, unknown, not applicable), and a check such as <code>if (!$%s)</code> reads it as false.',
                htmlspecialchars($short, ENT_NOQUOTES),
                htmlspecialchars($field, ENT_NOQUOTES),
                htmlspecialchars($field, ENT_NOQUOTES),
            ),
            severity: Severity::info(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/nullable_boolean',
                context: ['entity' => $class, 'field' => $field],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::info(),
                    title: 'Name the third state with an enum, or make the boolean required',
                    tags: ['integrity', 'mapping', 'enum'],
                ),
            ),
        )->toArray());
    }
}
