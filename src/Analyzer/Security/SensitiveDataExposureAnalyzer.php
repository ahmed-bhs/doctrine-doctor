<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Security;

use AhmedBhs\DoctrineDoctor\Analyzer\Concern\MetadataAnalyzerTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Concern\ShortClassNameTrait;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use AhmedBhs\DoctrineDoctor\Analyzer\MetadataAnalyzerInterface;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\PhpCodeParser;
use AhmedBhs\DoctrineDoctor\Collection\IssueCollection;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\SecurityIssue;
use AhmedBhs\DoctrineDoctor\Suggestion\SuggestionInterface;
use AhmedBhs\DoctrineDoctor\Utils\DescriptionHighlighter;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Webmozart\Assert\Assert;

/**
 * Detects sensitive data that might be exposed through serialization,
 * logging, or API responses.
 * Checks for:
 * - Password, token, secret fields without proper protection
 * - __toString() methods that expose sensitive data
 * - Missing JsonIgnore/SerializedIgnore annotations
 */
class SensitiveDataExposureAnalyzer implements MetadataAnalyzerInterface
{
    use MetadataAnalyzerTrait;
    use ShortClassNameTrait;

    private const array DEFAULT_SENSITIVE_PATTERNS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'private_key',
        'privatekey',
        'credit_card',
        'creditcard',
        'card_number',
        'cvv',
        'ssn',
        'social_security',
        'tax_id',
        'bank_account',
    ];

    private const array METADATA_PREFIXES = [
        'is_',           // is_credit_card_saved, is_verified
        'has_',          // has_payment_method, has_token
        'should_',       // should_save_card
        'can_',          // can_save_payment
        'allow_',        // allow_credit_card
        'enable_',       // enable_password_reset
        'require_',      // require_token
    ];

    private const array METADATA_SUFFIXES = [
        '_enabled',      // credit_card_enabled
        '_allowed',      // password_reset_allowed
        '_required',     // token_required
        '_count',        // failed_password_count
        '_at',           // password_reset_at (timestamps)
        '_date',         // token_expiry_date
        '_time',         // last_password_change_time
        '_reset',        // password_reset (action, not the password)
        '_expiry',       // token_expiry
        '_expires',      // token_expires
        '_changed',      // password_changed
        '_updated',      // token_updated
        '_created',      // token_created
        '_hash',         // password_hash (already hashed, not raw password)
        '_type',         // token_type
        '_length',       // password_length (configuration)
        '_min',          // password_min_length
        '_max',          // password_max_length
        '_policy',       // password_policy
        '_rules',        // password_rules
        '_strength',     // password_strength (score)
        '_question',     // secret_question (recovery text)
        '_score',        // password_score
        '_hint',         // password_hint
        '_complexity',   // password_complexity
    ];

    private readonly PhpCodeParser $phpCodeParser;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuggestionFactoryInterface $suggestionFactory,
        private readonly ?LoggerInterface $logger = null,
        ?PhpCodeParser $phpCodeParser = null,
        private readonly array $sensitivePatterns = self::DEFAULT_SENSITIVE_PATTERNS,
        private readonly ?ClassMetadataFactoryInterface $serializerMetadata = null,
    ) {
        $this->phpCodeParser = $phpCodeParser ?? new PhpCodeParser($logger);
    }

    /**
     * @return IssueCollection<SecurityIssue>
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
                        $entityIssues = $this->analyzeEntity($metadata);

                        foreach ($entityIssues as $entityIssue) {
                            yield $entityIssue;
                        }
                    }
                } catch (\Throwable $throwable) {
                    $this->logger?->error('SensitiveDataExposureAnalyzer failed', [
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
     * @return array<SecurityIssue>
     */
    private function analyzeEntity(ClassMetadata $classMetadata): array
    {

        $issues          = [];
        $entityClass     = $classMetadata->getName();
        $reflectionClass = $classMetadata->getReflectionClass();

        $sensitiveFields = $this->getSensitiveFields($classMetadata);

        if ([] === $sensitiveFields) {
            return [];
        }

        if ($reflectionClass->hasMethod('__toString')) {
            $issue = $this->checkToStringMethod($entityClass, $reflectionClass, $sensitiveFields);

            if ($issue instanceof SecurityIssue) {
                $issues[] = $issue;
            }
        }

        if ($reflectionClass->hasMethod('jsonSerialize')) {
            $issue = $this->checkJsonSerializeMethod($entityClass, $reflectionClass, $sensitiveFields);

            if ($issue instanceof SecurityIssue) {
                $issues[] = $issue;
            }
        }

        if ($reflectionClass->hasMethod('toArray')) {
            $issue = $this->checkToArrayMethod($entityClass, $reflectionClass, $sensitiveFields);

            if ($issue instanceof SecurityIssue) {
                $issues[] = $issue;
            }
        }

        foreach ($sensitiveFields as $sensitiveField) {
            $issue = $this->checkSerializationProtection($entityClass, $sensitiveField, $reflectionClass);

            if ($issue instanceof SecurityIssue) {
                $issues[] = $issue;
            }

            $getterIssue = $this->checkPublicGetter($entityClass, $sensitiveField, $reflectionClass);

            if ($getterIssue instanceof SecurityIssue) {
                $issues[] = $getterIssue;
            }
        }

        return $issues;
    }

    private function normalizeFieldName(string $fieldName): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $fieldName));
    }

    private function getSensitiveFields(ClassMetadata $classMetadata): array
    {

        $sensitiveFields = [];

        foreach ($classMetadata->getFieldNames() as $fieldName) {
            $normalized = $this->normalizeFieldName($fieldName);

            if ($this->isMetadataField($normalized)) {
                continue;
            }

            foreach ($this->sensitivePatterns as $pattern) {
                if (1 === preg_match('/(?:^|_)' . preg_quote((string) $pattern, '/') . '(?:_|$)/', $normalized)) {
                    $sensitiveFields[] = $fieldName;
                    break;
                }
            }
        }

        return $sensitiveFields;
    }

    /**
     * Check if a field name indicates metadata/flag rather than actual sensitive data.
     */
    private function isMetadataField(string $lowerFieldName): bool
    {
        foreach (self::METADATA_PREFIXES as $prefix) {
            if (str_starts_with($lowerFieldName, $prefix)) {
                return true;
            }
        }
        return array_any(self::METADATA_SUFFIXES, fn ($suffix) => str_ends_with($lowerFieldName, (string) $suffix));
    }

    private function checkToStringMethod(
        string $entityClass,
        \ReflectionClass $reflectionClass,
        array $sensitiveFields,
    ): ?SecurityIssue {
        $reflectionMethod = $reflectionClass->getMethod('__toString');

        if ($this->phpCodeParser->detectSensitiveExposure($reflectionMethod)) {
            return new SecurityIssue([
                'title'       => 'Sensitive data exposure in __toString() method',
                'description' => sprintf(
                    'Entity <code>%s</code> has a __toString() method that serializes the entire object, including sensitive fields (%s). ' .
                    'Those values appear in logs, error messages and debug output.',
                    htmlspecialchars($this->shortClassName($entityClass), ENT_NOQUOTES),
                    implode(', ', array_map(fn (string $field): string => DescriptionHighlighter::code('$' . $field), $sensitiveFields)),
                ),
                'severity'   => 'critical',
                'suggestion' => $this->createToStringSuggestion($entityClass, $reflectionMethod),
                'backtrace'  => [
                    'file' => $reflectionMethod->getFileName(),
                    'line' => $reflectionMethod->getStartLine(),
                ],
                'queries' => [],
            ]);
        }

        return null;
    }

    private function checkJsonSerializeMethod(
        string $entityClass,
        \ReflectionClass $reflectionClass,
        array $sensitiveFields,
    ): ?SecurityIssue {
        $reflectionMethod = $reflectionClass->getMethod('jsonSerialize');

        Assert::allString($sensitiveFields, '$sensitiveFields must contain only strings');
        /** @var array<string> $sensitiveFields */
        $exposedFields = $this->phpCodeParser->detectExposedSensitiveFields(
            $reflectionMethod,
            $sensitiveFields,
        );

        if ([] !== $exposedFields) {
            return new SecurityIssue([
                'title'       => 'Sensitive data in jsonSerialize() method',
                'description' => sprintf(
                    'Entity <code>%s</code> exposes sensitive fields in jsonSerialize(): %s. ' .
                    'Every JSON response that includes the entity sends these values to the client.',
                    htmlspecialchars($this->shortClassName($entityClass), ENT_NOQUOTES),
                    implode(', ', array_map(fn (string $field): string => DescriptionHighlighter::code('$' . $field), $exposedFields)),
                ),
                'severity'   => 'critical',
                'suggestion' => $this->createJsonSerializeSuggestion($entityClass, $reflectionMethod, $exposedFields),
                'backtrace'  => [
                    'file' => $reflectionMethod->getFileName(),
                    'line' => $reflectionMethod->getStartLine(),
                ],
                'queries' => [],
            ]);
        }

        return null;
    }

    private function checkToArrayMethod(
        string $entityClass,
        \ReflectionClass $reflectionClass,
        array $sensitiveFields,
    ): ?SecurityIssue {
        $reflectionMethod = $reflectionClass->getMethod('toArray');

        Assert::allString($sensitiveFields, '$sensitiveFields must contain only strings');
        /** @var array<string> $sensitiveFields */
        $exposedFields = $this->phpCodeParser->detectExposedSensitiveFields(
            $reflectionMethod,
            $sensitiveFields,
        );

        if ([] !== $exposedFields) {
            return new SecurityIssue([
                'title'       => 'Sensitive data in toArray() method',
                'description' => sprintf(
                    'Entity <code>%s</code> exposes sensitive fields in toArray(): %s. ' .
                    'Any serialization, log or API response built from toArray() leaks these values.',
                    htmlspecialchars($this->shortClassName($entityClass), ENT_NOQUOTES),
                    implode(', ', array_map(fn (string $field): string => DescriptionHighlighter::code('$' . $field), $exposedFields)),
                ),
                'severity'   => 'critical',
                'suggestion' => $this->createToArraySuggestion($entityClass, $reflectionMethod, $exposedFields),
                'backtrace'  => [
                    'file' => $reflectionMethod->getFileName(),
                    'line' => $reflectionMethod->getStartLine(),
                ],
                'queries' => [],
            ]);
        }

        return null;
    }

    /**
     * What the Symfony serializer mapping (attributes, XML or YAML, parent classes included) says of the field:
     * excluded when it is ignored, or left out of every group while other fields have groups; otherwise the groups
     * that serialize it.
     *
     * @return array{excluded: bool, groups: list<string>}
     */
    private function serializerMapping(string $entityClass, string $fieldName): array
    {
        if (null === $this->serializerMetadata) {
            return ['excluded' => false, 'groups' => []];
        }

        try {
            $attributes = $this->serializerMetadata->getMetadataFor($entityClass)->getAttributesMetadata();
        } catch (\Throwable $exception) {
            CaughtExceptions::record($exception);
            return ['excluded' => false, 'groups' => []];
        }

        $field = $attributes[$fieldName] ?? null;
        if (null !== $field && ($field->isIgnored() || [] !== $field->getGroups())) {
            return ['excluded' => $field->isIgnored(), 'groups' => array_values($field->getGroups())];
        }

        return ['excluded' => array_any($attributes, static fn ($attribute): bool => [] !== $attribute->getGroups()), 'groups' => []];
    }

    private function checkSerializationProtection(
        string $entityClass,
        string $fieldName,
        \ReflectionClass $reflectionClass,
    ): ?SecurityIssue {
        try {
            $property   = $reflectionClass->getProperty($fieldName);
            $docComment = $property->getDocComment();

            $hasProtection = false;

            if (
                false !== $docComment && (
                    str_contains($docComment, '@Ignore')
                || str_contains($docComment, '@JsonIgnore')
                || str_contains($docComment, '@SerializedIgnore')
                )
            ) {
                $hasProtection = true;
            }

            $attributes = $property->getAttributes();

            foreach ($attributes as $attribute) {
                $attrName = $attribute->getName();

                if (str_contains((string) $attrName, 'Ignore')) {
                    $hasProtection = true;
                    break;
                }
            }

            $mapping = $hasProtection ? ['excluded' => true, 'groups' => []] : $this->serializerMapping($entityClass, $fieldName);
            if (!$mapping['excluded']) {
                return new SecurityIssue([
                    'title'       => sprintf('Unprotected sensitive field: %s::$%s', $this->shortClassName($entityClass), $fieldName),
                    'description' => [] !== $mapping['groups']
                        ? sprintf(
                            'The sensitive field <code>$%s</code> of entity <code>%s</code> is in the serialization groups %s: every normalization with these groups includes it.',
                            htmlspecialchars($fieldName, ENT_NOQUOTES),
                            htmlspecialchars($this->shortClassName($entityClass), ENT_NOQUOTES),
                            implode(', ', array_map(static fn (mixed $group): string => DescriptionHighlighter::code((string) $group), $mapping['groups'])),
                        )
                        : sprintf(
                            'Nothing excludes the sensitive field <code>$%s</code> of entity <code>%s</code> from serialization (no #[Ignore], '
                            . 'no serialization group). Normalizing the entity, for an API response or a log context, includes it.',
                            htmlspecialchars($fieldName, ENT_NOQUOTES),
                            htmlspecialchars($this->shortClassName($entityClass), ENT_NOQUOTES),
                        ),
                    'severity'   => 'warning',
                    'suggestion' => $this->createProtectionSuggestion($entityClass, $fieldName),
                    'backtrace'  => [
                        'file' => $property->getDeclaringClass()->getFileName(),
                        'line' => $property->getDeclaringClass()->getStartLine(),
                    ],
                    'queries' => [],
                ]);
            }
        } catch (\ReflectionException $exception) {
            CaughtExceptions::record($exception);
        }

        return null;
    }

    private function checkPublicGetter(
        string $entityClass,
        string $fieldName,
        \ReflectionClass $reflectionClass,
    ): ?SecurityIssue {
        $getterNames = [
            'get' . ucfirst($fieldName),
            $fieldName,
        ];

        foreach ($getterNames as $getterName) {
            if (!$reflectionClass->hasMethod($getterName)) {
                continue;
            }

            $method = $reflectionClass->getMethod($getterName);

            if (!$method->isPublic()) {
                continue;
            }

            if ($method->getDeclaringClass()->getName() !== $entityClass) {
                continue;
            }

            $hasProtection = false;
            $attributes = $method->getAttributes();

            foreach ($attributes as $attribute) {
                if (str_contains($attribute->getName(), 'Ignore') || str_contains($attribute->getName(), 'SensitiveParameter')) {
                    $hasProtection = true;
                    break;
                }
            }

            $docComment = $method->getDocComment();
            if (false !== $docComment && (str_contains($docComment, '@internal') || str_contains($docComment, '@Ignore'))) {
                $hasProtection = true;
            }

            if ($hasProtection) {
                continue;
            }

            return new SecurityIssue([
                'title' => sprintf('Public getter exposes sensitive field: %s::%s()', $this->shortClassName($entityClass), $getterName),
                'description' => sprintf(
                    'Entity <code>%s</code> has a public getter <code>%s()</code> that returns the sensitive field <code>$%s</code>. '
                    . 'Any caller, including the serializer and templates, gets the raw value.',
                    htmlspecialchars($this->shortClassName($entityClass), ENT_NOQUOTES),
                    htmlspecialchars($getterName, ENT_NOQUOTES),
                    htmlspecialchars($fieldName, ENT_NOQUOTES),
                ),
                'severity' => 'info',
                'suggestion' => $this->createGetterSuggestion($entityClass, $fieldName, $getterName, $method),
                'backtrace' => [
                    'file' => $method->getFileName(),
                    'line' => $method->getStartLine(),
                ],
                'queries' => [],
            ]);
        }

        return null;
    }

    private function createGetterSuggestion(
        string $entityClass,
        string $fieldName,
        string $getterName,
        \ReflectionMethod $reflectionMethod,
    ): SuggestionInterface {
        $shortClassName = $this->shortClassName($entityClass);

        $code = "// Option 1: Restrict access via Symfony Serializer\n";
        $code .= "#[Ignore]\n";
        $code .= "public function {$getterName}(): string\n";
        $code .= "{\n";
        $code .= "    return \$this->{$fieldName};\n";
        $code .= "}\n\n";
        $code .= "// Option 2: Return masked value for display\n";
        $code .= "public function getMasked" . ucfirst($fieldName) . "(): string\n";
        $code .= "{\n";
        $code .= "    return str_repeat('*', max(0, strlen(\$this->{$fieldName}) - 4))\n";
        $code .= "        . substr(\$this->{$fieldName}, -4);\n";
        $code .= '}';

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/code_suggestion',
            context: [
                'description' => sprintf('Protect getter %s::%s() from exposing sensitive data', $shortClassName, $getterName),
                'code' => $code,
                'file_path' => $this->getFileLocation($reflectionMethod),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::security(),
                severity: Severity::info(),
                title: sprintf('Protect Sensitive Getter %s::%s()', $shortClassName, $getterName),
                tags: ['security', 'sensitive-data', 'getter'],
            ),
        );
    }

    private function createToStringSuggestion(string $entityClass, \ReflectionMethod $reflectionMethod): SuggestionInterface
    {
        $shortClassName = $this->shortClassName($entityClass);

        $code = "// In {$shortClassName} class:

";
        $code .= "public function __toString(): string
";
        $code .= "{
";
        $code .= "    //  Only expose non-sensitive data
";
        $code .= "    return sprintf(
";
        $code .= "        '%s #%d',
";
        $code .= "        self::class,
";
        $code .= "        \$this->id ?? 0
";
        $code .= "    );
";
        $code .= "    
";
        $code .= "    // NEVER do this:
";
        $code .= "    // return json_encode(\$this); // Exposes ALL fields including passwords!
";
        $code .= '}';

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/code_suggestion',
            context: [
                'description' => 'Rewrite __toString() to only expose non-sensitive data',
                'code' => $code,
                'file_path' => $this->getFileLocation($reflectionMethod),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::info(),
                title: 'Restrict Sensitive Data in __toString()',
                tags: ['code-quality'],
            ),
        );
    }

    private function createJsonSerializeSuggestion(
        string $entityClass,
        \ReflectionMethod $reflectionMethod,
        array $exposedFields,
    ): SuggestionInterface {
        $shortClassName = $this->shortClassName($entityClass);

        $code = "// In {$shortClassName} class:

";
        $code .= "public function jsonSerialize(): array
";
        $code .= "{
";
        $code .= "    return [
";
        $code .= "        'id' => \$this->id,
";
        $code .= "        'name' => \$this->name,
";
        $code .= "        //  Only include public, non-sensitive data
";
        $code .= "        
";
        $code .= "        // DO NOT include:
";

        foreach ($exposedFields as $exposedField) {
            $code .= "        // '{$exposedField}' => \$this->{$exposedField}, // SENSITIVE!
";
        }

        $code .= "    ];
";
        $code .= '}';

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/code_suggestion',
            context: [
                'description' => 'Remove sensitive fields from jsonSerialize()',
                'code' => $code,
                'file_path' => $this->getFileLocation($reflectionMethod),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::info(),
                title: 'Remove Sensitive Fields from jsonSerialize()',
                tags: ['code-quality'],
            ),
        );
    }

    private function createToArraySuggestion(
        string $entityClass,
        \ReflectionMethod $reflectionMethod,
        array $exposedFields,
    ): SuggestionInterface {
        $shortClassName = $this->shortClassName($entityClass);

        $code = "// In {$shortClassName} class:

";
        $code .= "public function toArray(): array
";
        $code .= "{
";
        $code .= "    return [
";
        $code .= "        'id' => \$this->id,
";
        $code .= "        //  Only include safe fields
";
        $code .= "        
";
        $code .= "        // DO NOT include sensitive fields:
";

        foreach ($exposedFields as $exposedField) {
            $code .= "        // '{$exposedField}' => \$this->{$exposedField}, // SENSITIVE DATA!
";
        }

        $code .= "    ];
";
        $code .= '}';

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/code_suggestion',
            context: [
                'description' => 'Remove sensitive fields from toArray()',
                'code' => $code,
                'file_path' => $this->getFileLocation($reflectionMethod),
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::info(),
                title: 'Remove Sensitive Fields from toArray()',
                tags: ['code-quality'],
            ),
        );
    }

    private function createProtectionSuggestion(string $entityClass, string $fieldName): SuggestionInterface
    {
        $shortClassName = $this->shortClassName($entityClass);
        $capitalizedFieldName = ucfirst($fieldName);

        $code = <<<PHP
            use Symfony\\Component\\Serializer\\Attribute\\Ignore;

            // In {$shortClassName}
            // Never written by the serializer (API, JSON, cache)
            #[Ignore]
            #[ORM\\Column]
            private string \${$fieldName};

            // Never shown in a stack trace or an error log
            public function set{$capitalizedFieldName}(#[\\SensitiveParameter] string \${$fieldName}): void
            {
                \$this->{$fieldName} = \${$fieldName};
            }
            PHP;

        return $this->suggestionFactory->createFromTemplate(
            templateName: 'Integrity/code_suggestion',
            context: [
                'title' => 'Keep the secret out of serialization and stack traces',
                'description' => 'Ignore the field in the serializer, and mark the setter parameter as sensitive. Better still, store the secret outside the database (a vault, an environment variable), or encrypted.',
                'code' => $code,
                'file_path' => '',
            ],
            suggestionMetadata: new SuggestionMetadata(
                type: SuggestionType::integrity(),
                severity: Severity::info(),
                title: 'Add Serialization and Parameter Protection',
                tags: ['code-quality'],
            ),
        );
    }

    private function getFileLocation(\ReflectionMethod $reflectionMethod): string
    {
        $filename = $reflectionMethod->getFileName();
        $line = $reflectionMethod->getStartLine();

        if (false === $filename || false === $line) {
            return 'unknown';
        }

        return sprintf('%s:%d', $filename, $line);
    }
}
