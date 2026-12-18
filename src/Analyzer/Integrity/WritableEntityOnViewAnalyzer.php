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
use AhmedBhs\DoctrineDoctor\DTO\IssueData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactoryInterface;
use AhmedBhs\DoctrineDoctor\Issue\IntegrityIssue;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionMetadata;
use AhmedBhs\DoctrineDoctor\ValueObject\SuggestionType;
use Doctrine\DBAL\Schema\View;
use Doctrine\ORM\EntityManagerInterface;

/**
 * An entity mapped on a database view without `readOnly: true`. A view is a stored SELECT: the unit of work still
 * tracks changes on its entities and sends an UPDATE at the next flush, which the database rejects (or, for a simple
 * updatable view, writes into the tables behind it).
 */
class WritableEntityOnViewAnalyzer implements DatabaseAuditAnalyzerInterface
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
                $views = [];
                $schemaManager = $this->entityManager->getConnection()->createSchemaManager();
                // introspectViews() replaces listViews() in recent DBAL 4 releases; DBAL 3.8 and early 4.x only have listViews().
                $listedViews = method_exists($schemaManager, 'introspectViews') ? $schemaManager->introspectViews() : $schemaManager->listViews();
                foreach ($listedViews as $view) {
                    $views[strtolower($this->viewName($view))] = true;
                }
                $allMetadata = [] === $views ? [] : $this->entityManager->getMetadataFactory()->getAllMetadata();
            } catch (\Throwable $exception) {
                CaughtExceptions::record($exception);
                return;
            }

            foreach ($allMetadata as $metadata) {
                if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || $metadata->isReadOnly) {
                    continue;
                }

                $table = $metadata->getTableName();
                if (isset($views[strtolower($table)])) {
                    yield $this->createIssue($metadata->getName(), $table);
                }
            }
        });
    }

    public function getName(): string
    {
        return 'Writable Entity On View Analyzer';
    }

    public function getDescription(): string
    {
        return 'Detects entities mapped on a database view without readOnly, which the unit of work still tries to write';
    }

    /**
     * The view name without its schema. DBAL 4 deprecates View::getName() in favour of getObjectName().
     */
    private function viewName(View $view): string
    {
        if (method_exists($view, 'getObjectName')) {
            /** @phpstan-ignore method.internalClass */
            return $view->getObjectName()->getUnqualifiedName()->getValue();
        }

        // PostgreSQL prefixes the schema: public.published_article
        $name = $view->getName(); // @phpstan-ignore method.internalClass

        return substr($name, (int) strrpos('.' . $name, '.'));
    }

    private function createIssue(string $class, string $view): IntegrityIssue
    {
        $short = $this->shortClassName($class);

        return new IntegrityIssue(new IssueData(
            type: IssueType::WRITABLE_ENTITY_ON_VIEW->value,
            title: sprintf('Entity on a View Without readOnly: %s', $short),
            description: sprintf(
                '<code>%s</code> is mapped on <code>%s</code>, which is a view in the database, but the entity is not read-only. '
                . 'The unit of work still tracks its changes and sends an UPDATE at the next flush: the database rejects it, '
                . 'or, for a simple updatable view, writes it into the tables behind the view.',
                htmlspecialchars($short, ENT_NOQUOTES),
                htmlspecialchars($view, ENT_NOQUOTES),
            ),
            severity: Severity::warning(),
            suggestion: $this->suggestionFactory->createFromTemplate(
                templateName: 'Integrity/writable_entity_on_view',
                context: ['entity' => $class, 'view' => $view],
                suggestionMetadata: new SuggestionMetadata(
                    type: SuggestionType::integrity(),
                    severity: Severity::warning(),
                    title: 'Mark the entity read-only',
                    tags: ['integrity', 'mapping', 'view', 'read-only'],
                ),
            ),
        )->toArray());
    }
}
