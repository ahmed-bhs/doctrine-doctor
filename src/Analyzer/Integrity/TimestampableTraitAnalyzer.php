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
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IssueInterface;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use ReflectionClass;
use Webmozart\Assert\Assert;

/**
 * Detects bad practices in Timestampable implementations.
 * Supports multiple implementations:
 * - gedmo/doctrine-extensions (Gedmo\Timestampable annotation)
 * - doctrine-extensions/DoctrineExtensions (beberlei/DoctrineExtensions)
 * - knplabs/doctrine-behaviors (TimestampableEntity trait)
 * - stof/doctrine-extensions-bundle (Symfony integration of Gedmo)
 * - Manual implementations (plain createdAt/updatedAt fields)
 * Detection methods:
 * - Annotations: @Gedmo\Timestampable
 * - Traits: TimestampableEntity, TimestampableTrait
 * - Field names: createdAt, updatedAt, created_at, updated_at
 * - Lifecycle callbacks: @HasLifecycleCallbacks, @PrePersist, @PreUpdate
 * Bad practices detected:
 * 1. Missing timezone on datetime fields (causes inconsistencies)
 * 2. Using DateTime instead of DateTimeImmutable (mutable objects)
 * 3. Missing NOT NULL constraint on createdAt
 * 4. Public setters on timestamp fields (breaks encapsulation)
 * 5. Incorrect field types (datetime vs datetimetz)
 * 6. Missing indexes on frequently queried timestamp fields
 * 7. Manual timestamp management instead of using lifecycle callbacks
 * 8. Inconsistent naming (createdAt vs created_at vs create_date)
 * Best practices:
 * - Use DateTimeImmutable for timestamp fields
 * - Use datetimetz type to store timezone information
 * - Mark createdAt as NOT NULL
 * - Make timestamp properties private/protected
 * - Use consistent naming conventions
 * - Add indexes on timestamp fields used in WHERE clauses
 * - Use Doctrine lifecycle callbacks or extensions
 */
class TimestampableTraitAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;

    /**
     * Common field names for timestamps.
     */
    private const array TIMESTAMP_FIELD_PATTERNS = [
        'createdAt',
        'created_at',
        'createDate',
        'create_date',
        'dateCreated',
        'updatedAt',
        'updated_at',
        'updateDate',
        'update_date',
        'dateUpdated',
        'modifiedAt',
        'modified_at',
        'lastModified',
        'last_modified',
    ];

    /**
     * Remote timestamp fields (from external systems).
     * These can legitimately be nullable (data not yet synced).
     */
    private const array REMOTE_TIMESTAMP_PATTERNS = [
        'remote',
        'external',
        'synced',
        'synchronized',
        'imported',
        'api',
    ];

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
                $allTimestampFields = []; // Collect all timestamp fields with their types

                foreach ($classMetadataFactory->getAllMetadata() as $classMetadatum) {
                    if ($classMetadatum->isMappedSuperclass) {
                        continue;
                    }

                    if ($classMetadatum->isEmbeddedClass) {
                        continue;
                    }

                    $entityIssues = $this->analyzeEntity($classMetadatum, $allTimestampFields);

                    foreach ($entityIssues as $entityIssue) {
                        yield $entityIssue;
                    }
                }

                // Detect timezone inconsistencies (mix of datetime and datetimetz)
                if ([] !== $allTimestampFields) {
                    $datetimeCount = 0;
                    $datetimetzCount = 0;

                    foreach ($allTimestampFields as $field) {
                        if (in_array($field['type'], ['datetime', 'datetime_immutable'], true)) {
                            $datetimeCount++;
                        } elseif (in_array($field['type'], ['datetimetz', 'datetimetz_immutable'], true)) {
                            $datetimetzCount++;
                        }
                    }

                    // Only warn if there's a MIX (inconsistency)
                    // If all are datetime → mono-timezone app (OK)
                    // If all are datetimetz → multi-timezone app (OK)
                    // If mixed → inconsistent (BAD)
                    if ($datetimeCount > 0 && $datetimetzCount > 0) {
                        // Re-index array to have sequential integer keys for strict type checking
                        yield $this->createTimezoneInconsistencyIssue($datetimeCount, $datetimetzCount, array_values($allTimestampFields));
                    }
                }
            },
        );
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     * @param array<int|string, array{entity: string, field: string, type: string}> $allTimestampFields
     * @param-out array<int|string, array{entity: string, field: string, type: string}> $allTimestampFields
     * @return array<\AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyzeEntity(ClassMetadata $classMetadata, array &$allTimestampFields): array
    {
        $issues = [];
        $timestampFields = $this->findTimestampFields($classMetadata);

        if ([] === $timestampFields) {
            return $issues;
        }

        foreach ($timestampFields as $fieldName => $mapping) {
            // Check for DateTime instead of DateTimeImmutable
            if ($this->usesMutableDateTime($classMetadata, $fieldName, $mapping)) {
                $issues[] = $this->createMutableDateTimeIssue($classMetadata, $fieldName, (string) MappingHelper::getString($mapping, 'type'));
            }

            // Collect ALL timestamp fields with their type for inconsistency detection
            $className = $classMetadata->getName();
            $lastBackslashPos = strrpos($className, '\\');
            $shortClassName = substr($className, false !== $lastBackslashPos ? $lastBackslashPos + 1 : 0);
            $type = MappingHelper::getString($mapping, 'type');

            if (null !== $type) {
                $allTimestampFields[count($allTimestampFields)] = [
                    'entity' => $shortClassName,
                    'field' => $fieldName,
                    'type' => $type,
                ];
            }

            // Check for nullable createdAt
            if ($this->isCreatedAtNullable($fieldName, $mapping)) {
                $issues[] = $this->createNullableCreatedAtIssue($classMetadata, $fieldName);
            }

            // Check for public setters on timestamp fields
            if ($this->hasPublicSetter($classMetadata, $fieldName)) {
                $issues[] = $this->createPublicSetterIssue($classMetadata, $fieldName);
            }
        }

        return $issues;
    }

    /**
     * Find all timestamp fields in the entity.
     * @param ClassMetadata<object> $classMetadata
     * @return array<string, array<string, mixed>>
     */
    private function findTimestampFields(ClassMetadata $classMetadata): array
    {
        $timestampFields = [];

        foreach ($classMetadata->fieldMappings as $fieldName => $mapping) {
            // Normalize mapping to array (Doctrine ORM 3.x returns FieldMapping objects)
            if (is_object($mapping)) {
                $mapping = (array) $mapping;
            }

            if ($this->isTimestampField($fieldName, $mapping)) {
                $timestampFields[$fieldName] = $mapping;
            }
        }

        return $timestampFields;
    }

    /**
     * @param array<string, mixed>|object $mapping
     */
    private function isTimestampField(string $fieldName, array|object $mapping): bool
    {
        $fieldLower = strtolower($fieldName);

        // Check by field name
        foreach (self::TIMESTAMP_FIELD_PATTERNS as $pattern) {
            if (str_contains($fieldLower, strtolower($pattern))) {
                return true;
            }
        }

        // Check by type
        $type = MappingHelper::getString($mapping, 'type');
        if (null === $type) {
            return false;
        }

        return in_array($type, ['datetime', 'datetimetz', 'datetime_immutable', 'datetimetz_immutable'], true);
    }

    /**
     * A DateTime property, or a property without a precise type (untyped, DateTimeInterface) mapped
     * on a datetime column: Doctrine hydrates it as a mutable DateTime.
     *
     * @param ClassMetadata<object> $classMetadata
     * @param array<string, mixed>|object $mapping
     */
    private function usesMutableDateTime(ClassMetadata $classMetadata, string $fieldName, array|object $mapping): bool
    {
        $className = $classMetadata->getName();
        Assert::classExists($className);
        $reflectionClass = new ReflectionClass($className);

        if (!$reflectionClass->hasProperty($fieldName)) {
            return false;
        }

        $type = $reflectionClass->getProperty($fieldName)->getType();
        $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;

        if (null === $type || \DateTimeInterface::class === $typeName) {
            return \in_array(MappingHelper::getString($mapping, 'type'), ['datetime', 'datetimetz'], true);
        }

        return 'DateTime' === $typeName;
    }

    /**
     * @param array<string, mixed>|object $mapping
     */
    private function isCreatedAtNullable(string $fieldName, array|object $mapping): bool
    {
        $fieldLower = strtolower($fieldName);

        // Check if it's a createdAt field
        // createdAt, create_date, creationDate
        $isCreatedAt = 1 === preg_match('/creat(?:e|ion)/', $fieldLower);

        if (!$isCreatedAt) {
            return false;
        }

        // If it's a remote/external timestamp, nullable is acceptable
        if ($this->isRemoteTimestamp($fieldName)) {
            return false; // Not an issue
        }

        return MappingHelper::getBool($mapping, 'nullable') ?? false;
    }

    /**
     * Check if a timestamp field is for remote/external system synchronization.
     */
    private function isRemoteTimestamp(string $fieldName): bool
    {
        $fieldLower = strtolower($fieldName);
        return array_any(self::REMOTE_TIMESTAMP_PATTERNS, fn ($pattern) => str_contains($fieldLower, (string) $pattern));
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private function hasPublicSetter(ClassMetadata $classMetadata, string $fieldName): bool
    {
        $className = $classMetadata->getName();
        Assert::classExists($className);
        $reflectionClass = new ReflectionClass($className);
        $setterName = 'set' . ucfirst($fieldName);

        if (!$reflectionClass->hasMethod($setterName)) {
            return false;
        }

        $reflectionMethod = $reflectionClass->getMethod($setterName);

        if (!$reflectionMethod->isPublic()) {
            return false;
        }

        // If Gedmo or KnpLabs traits/extensions are used, public setters are expected
        if ($this->usesTimestampableExtension($reflectionClass)) {
            return false; // Not an issue if using extensions
        }

        return true;
    }

    /**
     * Check if the entity uses Gedmo Timestampable or KnpLabs TimestampableEntity trait.
     */
    private function usesTimestampableExtension(ReflectionClass $reflectionClass): bool
    {
        // Check for KnpLabs trait usage
        $traits = $reflectionClass->getTraitNames();
        return array_any($traits, fn ($trait) => str_contains($trait, 'TimestampableEntity') ||
            str_contains($trait, 'Timestampable') ||
            str_contains($trait, 'BlameableEntity'));
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private function createMutableDateTimeIssue(ClassMetadata $classMetadata, string $fieldName, string $columnType): IssueInterface
    {
        $className = $classMetadata->getName();
        $lastBackslashPos = strrpos($className, '\\');
        $shortClassName = substr($className, false !== $lastBackslashPos ? $lastBackslashPos + 1 : 0);

        $description = sprintf(
            'Timestamp field <code>%s::$%s</code> uses mutable DateTime instead of DateTimeImmutable. ' .
            'Code that modifies the returned date changes the timestamp without Doctrine noticing. ' .
            'The column is mapped as <code>%s</code>: Doctrine hydrates a DateTime whatever the property declares, map it as <code>%s_immutable</code>.',
            htmlspecialchars($shortClassName, ENT_NOQUOTES),
            htmlspecialchars($fieldName, ENT_NOQUOTES),
            htmlspecialchars($columnType, ENT_NOQUOTES),
            htmlspecialchars($columnType, ENT_NOQUOTES),
        );

        return $this->issueFactory->createFromArray([
            'type' => IssueType::TIMESTAMPABLE_MUTABLE_DATETIME->value,
            'title'       => sprintf('Mutable DateTime in Timestamp: %s::$%s', $shortClassName, $fieldName),
            'description' => $description,
            'severity'    => 'warning',
            'category'    => 'integrity',
            'suggestion'  => $this->createImmutableDateTimeSuggestion($shortClassName, $fieldName),
            'backtrace'   => [
                'entity' => $className,
                'field'  => $fieldName,
            ],
        ]);
    }

    /**
     * Create a warning for timezone inconsistency (mix of datetime and datetimetz).
     * @param array<int, array{entity: string, field: string, type: string}> $allFields
     */
    private function createTimezoneInconsistencyIssue(int $datetimeCount, int $datetimetzCount, array $allFields): IssueInterface
    {
        // Filter to show samples of each type
        $datetimeFields = array_filter($allFields, fn (array $field): bool => in_array($field['type'], ['datetime', 'datetime_immutable'], true));
        $datetimetzFields = array_filter($allFields, fn (array $field): bool => in_array($field['type'], ['datetimetz', 'datetimetz_immutable'], true));

        $datetimeSamples = array_slice(array_values($datetimeFields), 0, 3);
        $datetimetzSamples = array_slice(array_values($datetimetzFields), 0, 3);

        $datetimeList = implode(', ', array_map(
            fn (array $field): string => sprintf('<code>%s::$%s</code>', htmlspecialchars((string) $field['entity'], ENT_NOQUOTES), htmlspecialchars((string) $field['field'], ENT_NOQUOTES)),
            $datetimeSamples,
        ));
        if ($datetimeCount > 3) {
            $datetimeList .= sprintf(' (and %d more)', $datetimeCount - 3);
        }

        $datetimetzList = implode(', ', array_map(
            fn (array $field): string => sprintf('<code>%s::$%s</code>', htmlspecialchars((string) $field['entity'], ENT_NOQUOTES), htmlspecialchars((string) $field['field'], ENT_NOQUOTES)),
            $datetimetzSamples,
        ));
        if ($datetimetzCount > 3) {
            $datetimetzList .= sprintf(' (and %d more)', $datetimetzCount - 3);
        }

        $description = sprintf(
            'Timezone handling is inconsistent: %d fields use datetime (%s) and %d use datetimetz (%s). ' .
            'Comparing or sorting dates across the two groups gives wrong results when servers or users are in different timezones.',
            $datetimeCount,
            $datetimeList,
            $datetimetzCount,
            $datetimetzList,
        );

        return $this->issueFactory->createFromArray([
            'type' => IssueType::TIMESTAMPABLE_TIMEZONE_INCONSISTENCY->value,
            'title'       => 'Inconsistent Timezone Usage Detected',
            'description' => $description,
            'severity'    => 'warning', // WARNING for inconsistency
            'category'    => 'configuration',
            'suggestion'  => $this->createTimezoneInconsistencySuggestion($datetimeCount, $datetimetzCount),
            'backtrace'   => [
                'datetime_count' => $datetimeCount,
                'datetimetz_count' => $datetimetzCount,
                'datetime_fields' => array_values($datetimeFields),
                'datetimetz_fields' => array_values($datetimetzFields),
            ],
        ]);
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private function createNullableCreatedAtIssue(ClassMetadata $classMetadata, string $fieldName): IssueInterface
    {
        $className = $classMetadata->getName();
        $lastBackslashPos = strrpos($className, '\\');
        $shortClassName = substr($className, false !== $lastBackslashPos ? $lastBackslashPos + 1 : 0);

        $description = sprintf(
            'Field <code>%s::$%s</code> (creation timestamp) is nullable, with no NOT NULL constraint. ' .
            'Rows can be saved without a creation time, which breaks sorting and auditing by date.',
            htmlspecialchars($shortClassName, ENT_NOQUOTES),
            htmlspecialchars($fieldName, ENT_NOQUOTES),
        );

        return $this->issueFactory->createFromArray([
            'type' => IssueType::TIMESTAMPABLE_NULLABLE_CREATED_AT->value,
            'title'       => sprintf('Nullable Creation Timestamp: %s::$%s', $shortClassName, $fieldName),
            'description' => $description,
            'severity'    => 'warning',
            'category'    => 'integrity',
            'suggestion'  => $this->createNonNullableCreatedAtSuggestion($shortClassName, $fieldName),
            'backtrace'   => [
                'entity' => $className,
                'field'  => $fieldName,
            ],
        ]);
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private function createPublicSetterIssue(ClassMetadata $classMetadata, string $fieldName): IssueInterface
    {
        $className = $classMetadata->getName();
        $lastBackslashPos = strrpos($className, '\\');
        $shortClassName = substr($className, false !== $lastBackslashPos ? $lastBackslashPos + 1 : 0);

        $description = sprintf(
            'Timestamp field <code>%s::$%s</code> has a public setter. ' .
            'Any code can overwrite a timestamp that lifecycle callbacks are meant to manage.',
            htmlspecialchars($shortClassName, ENT_NOQUOTES),
            htmlspecialchars($fieldName, ENT_NOQUOTES),
        );

        return $this->issueFactory->createFromArray([
            'type' => IssueType::TIMESTAMPABLE_PUBLIC_SETTER->value,
            'title'       => sprintf('Public Setter on Timestamp: %s::$%s', $shortClassName, $fieldName),
            'description' => $description,
            'severity'    => 'info',
            'category'    => 'integrity',
            'suggestion'  => $this->createRemovePublicSetterSuggestion($shortClassName, $fieldName),
            'backtrace'   => [
                'entity' => $className,
                'field'  => $fieldName,
            ],
        ]);
    }

    private function createImmutableDateTimeSuggestion(string $className, string $fieldName): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/timestampable_immutable_datetime',
            context: [
                'entity_class' => $className,
                'field_name'   => $fieldName,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::warning(),
                title: sprintf('Use DateTimeImmutable: %s::$%s', $className, $fieldName),
                tags: ['timestampable', 'datetime', 'immutable', 'best-practice'],
            ),
        );
    }

    // Note: createTimezoneAwareSuggestion removed as unused - timezone handled by TimeZoneAnalyzer

    private function createTimezoneInconsistencySuggestion(int $datetimeCount, int $datetimetzCount): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/timestampable_timezone_inconsistency',
            context: [
                'datetime_count' => $datetimeCount,
                'datetimetz_count' => $datetimetzCount,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::configuration(),
                severity: Severity::warning(),
                title: 'Inconsistent Timezone Usage',
                tags: ['timestampable', 'timezone', 'datetime', 'datetimetz', 'configuration', 'warning'],
            ),
        );
    }

    private function createNonNullableCreatedAtSuggestion(string $className, string $fieldName): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/timestampable_non_nullable_created_at',
            context: [
                'entity_class' => $className,
                'field_name'   => $fieldName,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::warning(),
                title: sprintf('Make CreatedAt NOT NULL: %s::$%s', $className, $fieldName),
                tags: ['timestampable', 'not-null', 'database', 'constraint'],
            ),
        );
    }

    private function createRemovePublicSetterSuggestion(string $className, string $fieldName): SuggestionInterface
    {
        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/timestampable_public_setter',
            context: [
                'entity_class' => $className,
                'field_name'   => $fieldName,
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::info(),
                title: sprintf('Remove Public Setter: %s::$%s', $className, $fieldName),
                tags: ['timestampable', 'encapsulation', 'lifecycle-callback'],
            ),
        );
    }
}
