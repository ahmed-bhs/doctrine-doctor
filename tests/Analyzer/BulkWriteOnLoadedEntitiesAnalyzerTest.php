<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Integrity\BulkWriteOnLoadedEntitiesAnalyzer;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CursorPaginationTest\LogEntry;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(BulkWriteOnLoadedEntitiesAnalyzer::class)]
final class BulkWriteOnLoadedEntitiesAnalyzerTest extends TestCase
{
    private EntityManager $entityManager;

    private BulkWriteOnLoadedEntitiesAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->entityManager = PlatformAnalyzerTestHelper::createTestEntityManager([\dirname(__DIR__) . '/Fixtures/Entity/CursorPaginationTest']);
        $this->analyzer = new BulkWriteOnLoadedEntitiesAnalyzer(
            $this->entityManager,
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
        );
    }

    #[Test]
    public function a_dql_bulk_update_after_loading_the_entities_leaves_them_stale(): void
    {
        $issues = $this->analyze(
            $this->loadEntries(),
            $this->sqlOf(sprintf("UPDATE %s l SET l.channel = 'archive' WHERE l.sequence < 10", LogEntry::class)),
        );

        self::assertCount(1, $issues);
        self::assertSame(IssueType::BULK_WRITE_ON_LOADED_ENTITIES->value, $issues[0]->getType());
        self::assertSame('Bulk UPDATE on Loaded Entities: cp_log_entry', $issues[0]->getTitle());
        self::assertStringContainsString('$em-&gt;clear()', $issues[0]->getSuggestion()?->getCode() ?? '');
    }

    #[Test]
    public function a_native_delete_after_loading_the_entities_leaves_them_stale(): void
    {
        $issues = $this->analyze($this->loadEntries(), 'DELETE FROM cp_log_entry WHERE created_at < ?');

        self::assertCount(1, $issues);
        self::assertSame('Bulk DELETE on Loaded Entities: cp_log_entry', $issues[0]->getTitle());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unitOfWorkWrites(): iterable
    {
        yield 'update by id' => ['UPDATE cp_log_entry SET channel = ? WHERE id = ?'];
        yield 'delete by id' => ['DELETE FROM cp_log_entry WHERE id = ?'];
    }

    #[Test]
    #[DataProvider('unitOfWorkWrites')]
    public function a_flush_writes_by_identifier_and_keeps_the_identity_map(string $write): void
    {
        self::assertCount(0, $this->analyze($this->loadEntries(), $write));
    }

    #[Test]
    public function a_bulk_write_before_loading_the_entities_is_safe(): void
    {
        self::assertCount(0, $this->analyze('DELETE FROM cp_log_entry WHERE created_at < ?', $this->loadEntries()));
    }

    #[Test]
    public function a_count_does_not_load_entities(): void
    {
        self::assertCount(0, $this->analyze('SELECT COUNT(*) FROM cp_log_entry c0_', 'DELETE FROM cp_log_entry WHERE created_at < ?'));
    }

    #[Test]
    public function a_table_that_no_entity_maps_is_ignored(): void
    {
        self::assertCount(0, $this->analyze('SELECT s0_.id AS id_0 FROM sessions s0_', 'DELETE FROM sessions WHERE sess_time < ?'));
    }

    #[Test]
    public function a_gedmo_tree_shift_updates_the_loaded_nodes_itself(): void
    {
        $collection = QueryDataBuilder::create()->addQuery($this->loadEntries())->build()->toArray();
        $collection[] = new QueryData(
            sql: 'UPDATE cp_log_entry SET sequence = sequence + 2 WHERE sequence >= ?',
            executionTime: $collection[0]->executionTime,
            backtrace: [['class' => 'Gedmo\\Tree\\Strategy\\ORM\\Nested', 'function' => 'shiftRL']],
        );

        self::assertCount(0, $this->analyzer->analyze(QueryDataCollection::fromArray($collection))->toArray());
    }

    private function loadEntries(): string
    {
        return $this->sqlOf(sprintf('SELECT l FROM %s l', LogEntry::class));
    }

    private function sqlOf(string $dql): string
    {
        $sql = $this->entityManager->createQuery($dql)->getSQL();
        self::assertIsString($sql);

        return $sql;
    }

    /**
     * @return list<\AhmedBhs\DoctrineDoctor\Issue\IssueInterface>
     */
    private function analyze(string ...$queries): array
    {
        $builder = QueryDataBuilder::create();
        foreach ($queries as $sql) {
            $builder->addQuery($sql);
        }

        return array_values($this->analyzer->analyze($builder->build())->toArray());
    }
}
