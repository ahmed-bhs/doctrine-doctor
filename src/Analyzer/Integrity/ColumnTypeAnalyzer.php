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
use AhmedBhs\DoctrineDoctor\Analyzer\DatabaseAuditAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactoryInterface;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * Analyzes Doctrine column types for best practices.
 * Detects:
 * - Use of 'object' type (deprecated, insecure)
 * - Use of 'array' type (serialization issues)
 * - Use of 'simple_array' for complex data
 * - Missing 'json' type for structured data
 * - Improper use of 'enum' type
 * - Use of mutable datetime types (should use immutable variants)
 */
class ColumnTypeAnalyzer implements DatabaseAuditAnalyzerInterface
{
    use MetadataAnalyzerTrait;
    use ShortClassNameTrait;

    // Deprecated/problematic types
    private const array PROBLEMATIC_TYPES = [
        'object' => [
            'severity'    => 'critical',
            'reason'      => 'Uses PHP serialize() which is insecure and fragile',
            'replacement' => 'json',
        ],
        'array' => [
            'severity'    => 'warning',
            'reason'      => 'Uses PHP serialize() which breaks with class changes',
            'replacement' => 'json',
        ],
    ];

    private const array MUTABLE_DATETIME_TYPES = [
        'datetime'    => 'datetime_immutable',
        'date'        => 'date_immutable',
        'time'        => 'time_immutable',
        'datetimetz'  => 'datetimetz_immutable',
    ];

    // Types that need validation
    private const int SIMPLE_ARRAY_MAX_LENGTH = 255;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly IssueFactoryInterface $issueFactory,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $excludedFields = ['mimeType', 'contentType', 'mediaType', 'fileType'],
    ) {
    }

    /**
     * @return IssueCollection<IntegrityIssue>
     */
    public function analyzeMetadata(): IssueCollection
    {
        return IssueCollection::fromGenerator(
            /**
             * @return \Generator<int, \AhmedBhs\DoctrineDoctor\Issue\IssueInterface, mixed, void>
             */
            function () {
                try {
                    $metadataFactory = $this->entityManager->getMetadataFactory();
                    $allMetadata     = $metadataFactory->getAllMetadata();

                    foreach ($allMetadata as $metadata) {
                        // A mapped superclass has no table of its own: its fields are reported on the entities
                        // that extend it, once.
                        if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                            continue;
                        }

                        $entityIssues = $this->analyzeEntity($metadata);

                        foreach ($entityIssues as $entityIssue) {
                            yield $entityIssue;
                        }
                    }
                } catch (\Throwable $throwable) {
                    $this->logger?->error('ColumnTypeAnalyzer failed', [
                        'exception' => $throwable::class,
                        'message' => $throwable->getMessage(),
                        'file' => $throwable->getFile(),
                        'line' => $throwable->getLine(),
                    ]);
                }
            },
        );
    }

    /**
     * @return array<IntegrityIssue>
     */
    private function analyzeEntity(ClassMetadata $classMetadata): array
    {

        $issues      = [];
        $entityClass = $classMetadata->getName();

        foreach ($classMetadata->fieldMappings as $fieldName => $mapping) {
            // Normalize mapping to array format (supports ORM 2.x arrays and ORM 3.x FieldMapping objects)
            $mappingArray = $this->normalizeMappingToArray($mapping);
            $type         = $mappingArray['type'] ?? null;

            // Check for problematic types (object, array)
            if (isset(self::PROBLEMATIC_TYPES[$type])) {
                $issues[] = $this->createProblematicTypeIssue(
                    $entityClass,
                    $fieldName,
                    $type,
                    self::PROBLEMATIC_TYPES[$type],
                );
            }

            // Check for simple_array misuse
            if ('simple_array' === $type) {
                $issue = $this->checkSimpleArrayUsage($entityClass, $fieldName, $mappingArray);

                if ($issue instanceof IntegrityIssue) {
                    $issues[] = $issue;
                }
            }

            // Check for missing enum type (PHP 8.1+)
            $issue = $this->checkForEnumOpportunity($entityClass, $fieldName, $mappingArray);

            if ($issue instanceof IntegrityIssue) {
                $issues[] = $issue;
            }

            // Check for mutable datetime types
            if (isset(self::MUTABLE_DATETIME_TYPES[$type])) {
                $issues[] = $this->createMutableDatetimeIssue(
                    $entityClass,
                    $fieldName,
                    $type,
                    self::MUTABLE_DATETIME_TYPES[$type],
                );
            }
        }

        return $issues;
    }

    /**
     * Normalize mapping to array format for compatibility with both ORM 2.x and 3.x.
     * ORM 2.x: fieldMappings contains arrays
     * ORM 3.x: fieldMappings contains FieldMapping objects
     */
    private function normalizeMappingToArray(array|object $mapping): array
    {
        if (is_array($mapping)) {
            // ORM 2.x - already an array
            return $mapping;
        }

        // ORM 3.x - FieldMapping object, convert to array
        $normalized = [];

        // Access public properties or use reflection to extract data
        if (property_exists($mapping, 'type')) {
            $normalized['type'] = $mapping->type;
        }

        if (property_exists($mapping, 'fieldName')) {
            $normalized['fieldName'] = $mapping->fieldName;
        }

        if (property_exists($mapping, 'length')) {
            $normalized['length'] = $mapping->length;
        }

        if (property_exists($mapping, 'nullable')) {
            $normalized['nullable'] = $mapping->nullable;
        }

        if (property_exists($mapping, 'columnName')) {
            $normalized['columnName'] = $mapping->columnName;
        }

        return $normalized;
    }

    private function createProblematicTypeIssue(
        string $entityClass,
        string $fieldName,
        string $type,
        array $typeInfo,
    ): IntegrityIssue {
        $shortClassName = $this->shortClassName($entityClass);
        $isVendor = $this->isVendorEntity($entityClass);

        // Adjust severity and message for vendor entities
        $severity = $typeInfo['severity'];
        $description = sprintf(
            'Field <code>%s::$%s</code> uses deprecated type <code>%s</code> instead of <code>%s</code>. %s.',
            htmlspecialchars($shortClassName, ENT_QUOTES),
            htmlspecialchars($fieldName, ENT_QUOTES),
            htmlspecialchars($type, ENT_QUOTES),
            htmlspecialchars($typeInfo['replacement'], ENT_QUOTES),
            $typeInfo['reason'],
        );

        if ($isVendor) {
            // Downgrade severity for vendor code
            $severityEnum = Severity::from($severity);
            $severity = $severityEnum->isCritical() ? 'warning' : 'info';

            $description .= sprintf(
                ' The entity comes from a vendor dependency, so its mapping cannot be changed in place.',
            );
        }

        /** @var IntegrityIssue $issue */
        $issue = $this->issueFactory->createFromArray(['type' => IssueType::INTEGRITY_GENERIC->value,
            'title'       => sprintf(
                'Problematic column type "%s" in %s::$%s%s',
                $type,
                $shortClassName,
                $fieldName,
                $isVendor ? ' (vendor dependency)' : '',
            ),
            'description' => $description,
            'severity'    => $severity,
            'suggestion'  => $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/code_suggestion',
                context: [
                    'description' => $isVendor
                        ? sprintf('Vendor entity - consider creating local override or opening vendor issue')
                        : sprintf('Replace "%s" type with "%s"', $type, $typeInfo['replacement']),
                    'code' => $isVendor
                        ? $this->generateVendorOverrideCode($entityClass, $fieldName, $typeInfo['replacement'])
                        : $this->generateTypeReplacementCode($entityClass, $fieldName, $type),
                    'file_path' => $entityClass,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::info(),
                    title: 'Use a Safer Column Type',
                    tags: ['code-quality'],
                ),
            ),
            'backtrace' => null,
            'queries'   => [],
            'entity'    => $entityClass,
            'field'     => $fieldName,
        ]);
        return $issue;
    }

    private function checkSimpleArrayUsage(
        string $entityClass,
        string $fieldName,
        array $mapping,
    ): ?IntegrityIssue {
        $shortClassName = $this->shortClassName($entityClass);

        // simple_array stores as comma-separated string
        // Issues:
        // 1. Cannot contain commas in values
        // 2. Limited to 255 characters by default
        // 3. No validation
        // 4. Always returns strings (no type preservation)

        $length = $mapping['length'] ?? 255;

        if ($length <= self::SIMPLE_ARRAY_MAX_LENGTH) {
            /** @var IntegrityIssue $issue */
            $issue = $this->issueFactory->createFromArray(['type' => IssueType::INTEGRITY_GENERIC->value,
                'title'       => sprintf('simple_array type with limited length in %s::$%s', $shortClassName, $fieldName),
                'description' => sprintf(
                    'Field <code>%s::$%s</code> uses <code>simple_array</code> type with length=%d instead of <code>json</code>. ' .
                    'Items cannot contain commas, are always read back as strings, and the list is cut at the column length.',
                    htmlspecialchars($shortClassName, ENT_QUOTES),
                    htmlspecialchars($fieldName, ENT_QUOTES),
                    $length,
                ),
                'severity'   => 'info',
                'suggestion' => $this->suggestionFactory->createFromTemplate(
                    templateName: 'Integrity/code_suggestion',
                    context: [
                        'description' => 'Replace simple_array with json type',
                        'code' => $this->generateSimpleArrayMigrationCode($entityClass, $fieldName),
                        'file_path' => $entityClass,
                    ],
                    suggestionMetadata: new SuggestionMetadata(
                        type: SuggestionType::integrity(),
                        severity: Severity::info(),
                        title: 'Replace simple_array with json',
                        tags: ['code-quality'],
                    ),
                ),
                'backtrace' => null,
                'queries'   => [],
                'entity'    => $entityClass,
                'field'     => $fieldName,
            ]);
            return $issue;
        }

        return null;
    }

    /**
     * @param class-string $entityClass
     */
    private function checkForEnumOpportunity(
        string $entityClass,
        string $fieldName,
        array $mapping,
    ): ?IntegrityIssue {
        $type = $mapping['type'] ?? null;

        if ('string' !== $type) {
            return null;
        }

        if (\in_array($fieldName, $this->excludedFields, true)) {
            return null;
        }

        // Pre-filter on field name to avoid unnecessary DB queries
        if (!$this->matchesEnumPattern($fieldName) || $this->isOpenVocabulary($fieldName)) {
            return null;
        }

        $analysis = $this->analyzeDistinctValues($entityClass, $fieldName, $mapping);

        // Not enough data to conclude
        if ($analysis['total'] < 10) {
            return null;
        }

        // Not an enum: too many distinct values or ratio too high. A single value says nothing about the set.
        if ($analysis['distinct'] < 2 || $analysis['distinct'] > 15 || $analysis['ratio'] > 0.03) {
            return null;
        }

        $shortClassName = $this->shortClassName($entityClass);

        /** @var IntegrityIssue $issue */
        $issue = $this->issueFactory->createFromArray(['type' => IssueType::INTEGRITY_GENERIC->value,
            'title'       => sprintf('String field with enum-like values: %s::$%s', $shortClassName, $fieldName),
            'description' => sprintf(
                'Field <code>%s::$%s</code> has only %d distinct values across %d rows (%.1f%% uniqueness). ' .
                'It looks like a fixed set stored as free strings instead of a native enum, so nothing stops an invalid value.',
                htmlspecialchars($shortClassName, ENT_QUOTES),
                htmlspecialchars($fieldName, ENT_QUOTES),
                $analysis['distinct'],
                $analysis['total'],
                $analysis['ratio'] * 100,
            ),
            'severity'   => 'info',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/code_suggestion',
                context: [
                    'description' => 'Migrate to PHP 8.1+ native enum',
                    'code' => $this->generateEnumMigrationCode($entityClass, $fieldName),
                    'file_path' => $entityClass,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::info(),
                    title: 'Migrate to a Native PHP Enum',
                    tags: ['code-quality'],
                ),
            ),
            'backtrace' => null,
            'queries'   => [],
            'entity'    => $entityClass,
            'field'     => $fieldName,
        ]);
        return $issue;
    }

    /**
     * Analyze distinct values in the database to determine if field looks like an enum.
     *
     * @param class-string $entityClass
     * @param array<string, mixed> $mapping
     * @return array{distinct: int, total: int, ratio: float}
     */
    private function analyzeDistinctValues(string $entityClass, string $fieldName, array $mapping): array
    {
        try {
            $metadata = $this->entityManager->getClassMetadata($entityClass);
            $tableName = $metadata->getTableName();
            $columnName = $mapping['columnName'] ?? $fieldName;

            $sql = sprintf(
                'SELECT COUNT(DISTINCT `%s`) as d, COUNT(*) as t FROM `%s`',
                $columnName,
                $tableName,
            );
            $result = $this->entityManager->getConnection()->executeQuery($sql)->fetchAssociative();

            if (false === $result || 0 === (int) $result['t']) {
                return ['distinct' => 0, 'total' => 0, 'ratio' => 1.0];
            }

            $distinct = (int) $result['d'];
            $total = (int) $result['t'];

            return [
                'distinct' => $distinct,
                'total' => $total,
                'ratio' => $total > 0 ? $distinct / $total : 1.0,
            ];
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return ['distinct' => 0, 'total' => 0, 'ratio' => 1.0];
        }
    }

    /**
     * Values from an open list: standard codes (currencies, countries, languages, MIME types, time zones) or codes
     * that identify other records. Few values in today's rows do not make them a closed enum.
     */
    private function isOpenVocabulary(string $fieldName): bool
    {
        $lower = strtolower($fieldName);

        return str_ends_with($lower, 'code')
            || array_any(['currency', 'country', 'language', 'locale', 'mime', 'contenttype', 'timezone', 'extension'], static fn (string $word): bool => str_contains($lower, $word));
    }

    /**
     * Check if field name matches common enum-like patterns.
     */
    private function matchesEnumPattern(string $fieldName): bool
    {
        $enumPatterns = [
            'status', 'state', 'type', 'kind', 'role', 'level',
            'priority', 'category', 'mode', 'phase', 'stage',
            'gender', 'sex', 'country', 'language', 'currency',
            'color', 'colour', 'size', 'visibility', 'access',
            'tier', 'grade', 'rank', 'frequency', 'direction',
            'action', 'method', 'source', 'origin', 'format', 'unit',
        ];

        $lowerFieldName = strtolower($fieldName);
        return array_any($enumPatterns, fn ($pattern) => str_contains($lowerFieldName, (string) $pattern));
    }

    private function generateTypeReplacementCode(
        string $entityClass,
        string $fieldName,
        string $oldType,
    ): string {
        $shortClassName = $this->shortClassName($entityClass);

        $code = "// In {$shortClassName} entity:

";

        if ('object' === $oldType) {
            $code .= "// BEFORE - Insecure and fragile:
";
            $code .= "#[ORM\Column(type: 'object')]
";
            $code .= "private object \${$fieldName};

";

            $code .= "//  AFTER - Secure and maintainable:
";
            $code .= "#[ORM\Column(type: 'json')]
";
            $code .= "private array \${$fieldName};

";

            $code .= "// Migration:
";
            $code .= "// 1. Change type to 'json'
";
            $code .= "// 2. Update getter/setter to work with arrays
";
            $code .= "// 3. Run: doctrine:migrations:diff
";
            $code .= "// 4. Run: doctrine:migrations:migrate

";

            $code .= "// If you need object behavior, use a DTO:
";
            $code .= 'private function get' . ucfirst($fieldName) . "(): MyDataObject
";
            $code .= "{
";
            $code .= "    return new MyDataObject(\$this->{$fieldName});
";
            $code .= "}
";
        } elseif ('array' === $oldType) {
            $code .= "// BEFORE - Uses serialize():
";
            $code .= "#[ORM\Column(type: 'array')]
";
            $code .= "private array \${$fieldName};

";

            $code .= "//  AFTER - Uses JSON:
";
            $code .= "#[ORM\Column(type: 'json')]
";
            $code .= "private array \${$fieldName};

";

            $code .= "// Benefits:
";
            $code .= "// - JSON is portable (works across languages)
";
            $code .= "// - No class autoloading issues
";
            $code .= "// - Can query JSON fields in database
";
            $code .= "// - Better performance
";
        }

        return $code;
    }

    private function generateSimpleArrayMigrationCode(string $entityClass, string $fieldName): string
    {
        $shortClassName = $this->shortClassName($entityClass);

        $code = "// In {$shortClassName} entity:

";
        $code .= "// BEFORE - simple_array limitations:
";
        $code .= "#[ORM\Column(type: 'simple_array')]
";
        $code .= "private array \${$fieldName};
";
        $code .= "// Limitations:
";
        $code .= "// - Cannot contain commas in values
";
        $code .= "// - Limited to 255 characters
";
        $code .= "// - Returns strings only (no type preservation)
";
        $code .= "// - Stores as: 'value1,value2,value3'

";

        $code .= "//  AFTER - json type:
";
        $code .= "#[ORM\Column(type: 'json')]
";
        $code .= "private array \${$fieldName};
";
        $code .= "// Benefits:
";
        $code .= "// - Can contain any character
";
        $code .= "// - No length limitation
";
        $code .= "// - Preserves types (numbers, booleans, nested arrays)
";
        $code .= "// - Stores as: '[\"value1\",\"value2\",\"value3\"]'
";
        $code .= "// - Can be queried with JSON functions

";

        $code .= "// Migration:
";
        $code .= "// No data migration needed if values don't contain commas!
";

        return $code . "// Doctrine will automatically convert format on first save
";
    }

    private function generateEnumMigrationCode(string $entityClass, string $fieldName): string
    {
        $shortClassName = $this->shortClassName($entityClass);
        $enumName       = ucfirst($fieldName) . 'Enum';

        $code = "// Step 1: Create the enum
";
        $code .= "// src/Enum/{$enumName}.php

";
        $code .= "namespace App\Enum;

";
        $code .= "enum {$enumName}: string
";
        $code .= "{
";
        $code .= "    case DRAFT = 'draft';
";
        $code .= "    case PUBLISHED = 'published';
";
        $code .= "    case ARCHIVED = 'archived';

";
        $code .= "    public function label(): string
";
        $code .= "    {
";
        $code .= "        return match(\$this) {
";
        $code .= "            self::DRAFT => 'Draft',
";
        $code .= "            self::PUBLISHED => 'Published',
";
        $code .= "            self::ARCHIVED => 'Archived',
";
        $code .= "        };
";
        $code .= "    }
";
        $code .= "}

";

        $code .= "// Step 2: Update entity
";
        $code .= "// {$shortClassName}.php

";
        $code .= "use App\Enum\{{$enumName}};

";
        $code .= "// BEFORE:
";
        $code .= "#[ORM\Column(type: 'string', length: 20)]
";
        $code .= "private string \${$fieldName};

";

        $code .= "//  AFTER:
";
        $code .= "#[ORM\Column(type: 'string', enumType: {$enumName}::class)]
";
        $code .= "private {$enumName} \${$fieldName};

";

        $code .= "// Benefits:
";
        $code .= "// - Type safety: IDE autocomplete
";
        $code .= "// - Cannot set invalid values
";
        $code .= "// - Refactoring-friendly
";
        $code .= "// - Self-documenting

";

        $code .= "// Usage:
";
        $code .= '$entity->set' . ucfirst($fieldName) . "({$enumName}::PUBLISHED);
";
        $code .= 'if ($entity->get' . ucfirst($fieldName) . "() === {$enumName}::DRAFT) {
";
        $code .= "    // Type-safe comparison!
";

        return $code . "}
";
    }

    /**
     * Check if an entity class is from a vendor dependency.
     * Simply checks if the file path contains /vendor/ directory.
     */
    private function isVendorEntity(string $entityClass): bool
    {
        try {
            /** @var class-string $entityClass */
            $reflectionClass = new ReflectionClass($entityClass);
            $filename = $reflectionClass->getFileName();

            if (false === $filename) {
                return false;
            }

            // Check if file is in vendor directory
            return str_contains($filename, '/vendor/') || str_contains($filename, '\\vendor\\');
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return false;
        }
    }

    /**
     * Generate code suggestion for overriding vendor entity field.
     */
    private function generateVendorOverrideCode(
        string $vendorEntityClass,
        string $fieldName,
        string $newType,
    ): string {
        $vendorShortName = $this->shortClassName($vendorEntityClass);

        $code = "Vendor entity - cannot modify directly.

";
        $code .= "Options:
";
        $code .= "1. Create local entity extending {$vendorShortName} with overridden field
";
        $code .= "2. Open issue with vendor ({$vendorEntityClass})
";
        $code .= "3. Accept as vendor limitation

";
        $code .= "If creating override:
";
        $code .= "#[ORM\Column(type: '{$newType}')]
";
        $code .= "protected \${$fieldName};
";

        return $code;
    }

    private function createMutableDatetimeIssue(
        string $entityClass,
        string $fieldName,
        string $type,
        string $immutableType,
    ): IntegrityIssue {
        $shortClassName = $this->shortClassName($entityClass);

        /** @var IntegrityIssue $issue */
        $issue = $this->issueFactory->createFromArray([
            'type' => IssueType::INTEGRITY_GENERIC->value,
            'title' => sprintf(
                'Mutable datetime type "%s" in %s::$%s',
                $type,
                $shortClassName,
                $fieldName,
            ),
            'description' => sprintf(
                'Field <code>%s::$%s</code> uses mutable type <code>%s</code> instead of <code>%s</code>. '
                . 'Modifying the DateTime returned by a getter changes the entity without Doctrine detecting it, so the change is not saved.',
                htmlspecialchars($shortClassName, ENT_QUOTES),
                htmlspecialchars($fieldName, ENT_QUOTES),
                htmlspecialchars($type, ENT_QUOTES),
                htmlspecialchars($immutableType, ENT_QUOTES),
            ),
            'severity'   => 'info',
            'suggestion' => $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/code_suggestion',
                context: [
                    'description' => sprintf('Replace "%s" with "%s"', $type, $immutableType),
                    'code' => $this->generateMutableDatetimeCode($entityClass, $fieldName, $type, $immutableType),
                    'file_path' => $entityClass,
                ],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::info(),
                    title: 'Use Immutable Datetime Type',
                    tags: ['code-quality'],
                ),
            ),
            'backtrace' => null,
            'queries'   => [],
            'entity'    => $entityClass,
            'field'     => $fieldName,
        ]);

        return $issue;
    }

    private function generateMutableDatetimeCode(
        string $entityClass,
        string $fieldName,
        string $type,
        string $immutableType,
    ): string {
        $shortClassName = $this->shortClassName($entityClass);

        return "// In {$shortClassName} entity:\n\n"
            . "// BEFORE - mutable, silent corruption risk:\n"
            . "#[ORM\Column(type: '{$type}')]\n"
            . "private \DateTime \${$fieldName};\n\n"
            . "// AFTER - immutable, safe:\n"
            . "#[ORM\Column(type: '{$immutableType}')]\n"
            . "private \DateTimeImmutable \${$fieldName};\n\n"
            . "// Getters/setters: update type hints accordingly\n"
            . "public function get" . ucfirst($fieldName) . "(): \DateTimeImmutable { ... }\n"
            . "public function set" . ucfirst($fieldName) . "(\DateTimeImmutable \${$fieldName}): void { ... }\n";
    }
}
