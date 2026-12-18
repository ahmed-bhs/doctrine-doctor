<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Performance\StructuralMissingIndexAnalyzer;
use AhmedBhs\DoctrineDoctor\Collection\QueryDataCollection;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\Category;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\Product;
use AhmedBhs\DoctrineDoctor\Tests\Integration\DatabaseTestCase;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\ValueObject\Severity;
use Doctrine\Deprecations\PHPUnit\VerifyDeprecations;
use PHPUnit\Framework\Attributes\Test;

/**
 * Proves the analyzer flags a missing index on a tiny table (no EXPLAIN,
 * no row-count threshold), and stays silent once a leading index exists.
 */
final class StructuralMissingIndexAnalyzerIntegrationTest extends DatabaseTestCase
{
    use VerifyDeprecations;

    private StructuralMissingIndexAnalyzer $structuralMissingIndexAnalyzer;

    protected function setUp(): void
    {
        // DBAL 4 deprecates these schema/connection APIs, removed in DBAL 5.
        $this->expectNoDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/6886');
        $this->expectNoDeprecationWithIdentifier('https://github.com/doctrine/dbal/pull/6867');
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('PDO SQLite extension is not available');
        }

        parent::setUp();

        $this->structuralMissingIndexAnalyzer = new StructuralMissingIndexAnalyzer(
            suggestionFactory: PlatformAnalyzerTestHelper::createSuggestionFactory(),
            connection: $this->connection,
        );

        $this->createSchema([Product::class, Category::class]);
    }

    #[Test]
    public function it_flags_unindexed_equality_filter_on_a_tiny_table(): void
    {
        $category = new Category();
        $category->setName('Electronics');
        $this->entityManager->persist($category);

        $product = new Product();
        $product->setName('Single product');
        $product->setPrice(9.99);
        $product->setStock(1);
        $product->setCategory($category);
        $this->entityManager->persist($product);

        $this->entityManager->flush();

        $queryDataCollection = QueryDataCollection::fromArray([
            new QueryData(
                sql: "SELECT * FROM products WHERE stock = 1",
                executionTime: \AhmedBhs\DoctrineDoctor\ValueObject\QueryExecutionTime::fromMilliseconds(1),
                params: [],
                backtrace: ['file' => __FILE__, 'line' => __LINE__], // @phpstan-ignore-line argument.type
            ),
        ]);

        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($queryDataCollection);

        self::assertCount(1, $issueCollection);

        $issue = $issueCollection->toArray()[0];
        self::assertSame(Severity::INFO, $issue->getSeverity());
        self::assertStringContainsString('stock', $issue->getDescription());
    }

    #[Test]
    public function it_stays_silent_when_a_leading_index_already_covers_the_filter(): void
    {
        $category = new Category();
        $category->setName('Books');
        $this->entityManager->persist($category);

        $product = new Product();
        $product->setName('Single book');
        $product->setPrice(9.99);
        $product->setStock(1);
        $product->setCategory($category);
        $this->entityManager->persist($product);

        $this->entityManager->flush();

        $this->connection->executeStatement('CREATE INDEX idx_products_stock ON products (stock)');

        $queryDataCollection = QueryDataCollection::fromArray([
            new QueryData(
                sql: "SELECT * FROM products WHERE stock = 1",
                executionTime: \AhmedBhs\DoctrineDoctor\ValueObject\QueryExecutionTime::fromMilliseconds(1),
                params: [],
                backtrace: ['file' => __FILE__, 'line' => __LINE__], // @phpstan-ignore-line argument.type
            ),
        ]);

        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($queryDataCollection);

        self::assertCount(0, $issueCollection);
    }

    #[Test]
    public function it_does_not_flag_the_primary_key_equality_filter(): void
    {
        $category = new Category();
        $category->setName('Toys');
        $this->entityManager->persist($category);

        $product = new Product();
        $product->setName('Single toy');
        $product->setPrice(9.99);
        $product->setStock(1);
        $product->setCategory($category);
        $this->entityManager->persist($product);

        $this->entityManager->flush();

        $queryDataCollection = QueryDataCollection::fromArray([
            new QueryData(
                sql: "SELECT * FROM products WHERE id = 1",
                executionTime: \AhmedBhs\DoctrineDoctor\ValueObject\QueryExecutionTime::fromMilliseconds(1),
                params: [],
                backtrace: ['file' => __FILE__, 'line' => __LINE__], // @phpstan-ignore-line argument.type
            ),
        ]);

        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($queryDataCollection);

        self::assertCount(0, $issueCollection);
    }

    #[Test]
    public function it_checks_a_joined_table_column_against_the_joined_table_indexes(): void
    {
        // products.category_id has the foreign key index: the filter is not on categories.
        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($this->queries(
            'SELECT c0_.id FROM categories c0_ INNER JOIN products p1_ ON c0_.id = p1_.category_id WHERE p1_.category_id = 1',
        ));

        self::assertCount(0, $issueCollection);
    }

    #[Test]
    public function it_reports_an_unindexed_joined_table_column_on_the_joined_table(): void
    {
        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($this->queries(
            'SELECT c0_.id FROM categories c0_ INNER JOIN products p1_ ON c0_.id = p1_.category_id WHERE p1_.stock = 1',
        ));

        self::assertCount(1, $issueCollection);
        $description = $issueCollection->toArray()[0]->getDescription();
        self::assertStringContainsString('<code>products</code>', $description);
        self::assertStringContainsString('<code>stock</code>', $description);
    }

    #[Test]
    public function it_resolves_a_joined_table_referenced_by_its_name(): void
    {
        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($this->queries(
            'SELECT c0_.id FROM categories c0_ INNER JOIN products ON c0_.id = products.category_id WHERE products.category_id = 1',
        ));

        self::assertCount(0, $issueCollection);
    }

    #[Test]
    public function it_does_not_flag_a_boolean_column(): void
    {
        // Two values: the optimizer would scan the table rather than use such an index.
        $this->connection->executeStatement('CREATE TABLE flags (id INTEGER PRIMARY KEY, enabled BOOLEAN NOT NULL)');

        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($this->queries(
            'SELECT f0_.id FROM flags f0_ WHERE f0_.enabled = 1',
        ));

        self::assertCount(0, $issueCollection);
    }

    #[Test]
    public function it_takes_a_boolean_column_from_the_mapping_whatever_the_database_type(): void
    {
        // The mapping says boolean, the column is a plain integer: the mapping wins, and the table is not read for it.
        $this->connection->executeStatement('CREATE TABLE nb_quote (id INTEGER PRIMARY KEY, accepted INTEGER NULL, archived INTEGER NOT NULL, note VARCHAR(255) NULL)');
        $analyzer = new StructuralMissingIndexAnalyzer(
            suggestionFactory: PlatformAnalyzerTestHelper::createSuggestionFactory(),
            connection: $this->connection,
            entityManager: $this->entityManager,
        );

        $issueCollection = $analyzer->analyze($this->queries(
            'SELECT n0_.id FROM nb_quote n0_ WHERE n0_.archived = 0',
        ));

        self::assertCount(0, $issueCollection);
    }

    #[Test]
    public function it_knows_the_boolean_columns_every_class_of_a_single_table_hierarchy_adds(): void
    {
        // Cats and fish share one table: the boolean of each subclass is known, whichever was read last.
        $this->connection->executeStatement('CREATE TABLE inh_animals (id INTEGER PRIMARY KEY, name VARCHAR(100), type VARCHAR(255), isIndoor INTEGER NULL, isSaltwater INTEGER NULL)');
        $analyzer = new StructuralMissingIndexAnalyzer(
            suggestionFactory: PlatformAnalyzerTestHelper::createSuggestionFactory(),
            connection: $this->connection,
            entityManager: $this->entityManager,
        );

        foreach (['isIndoor', 'isSaltwater'] as $column) {
            $issueCollection = $analyzer->analyze($this->queries(sprintf('SELECT i0_.id FROM inh_animals i0_ WHERE i0_.%s = 1', $column)));

            self::assertCount(0, $issueCollection, $column);
        }

        // A string column of the same table is still reported.
        self::assertCount(1, $analyzer->analyze($this->queries("SELECT i0_.id FROM inh_animals i0_ WHERE i0_.name = 'Tom'")));
    }

    #[Test]
    public function it_skips_non_select_queries(): void
    {
        $queryDataCollection = QueryDataCollection::fromArray([
            new QueryData(
                sql: 'UPDATE products SET stock = 100 WHERE id = 1',
                executionTime: \AhmedBhs\DoctrineDoctor\ValueObject\QueryExecutionTime::fromMilliseconds(1),
                params: [],
                backtrace: ['file' => __FILE__, 'line' => __LINE__], // @phpstan-ignore-line argument.type
            ),
        ]);

        $issueCollection = $this->structuralMissingIndexAnalyzer->analyze($queryDataCollection);

        self::assertCount(0, $issueCollection);
    }

    private function queries(string $sql): QueryDataCollection
    {
        return QueryDataCollection::fromArray([
            new QueryData(
                sql: $sql,
                executionTime: \AhmedBhs\DoctrineDoctor\ValueObject\QueryExecutionTime::fromMilliseconds(1),
                params: [],
                backtrace: ['file' => __FILE__, 'line' => __LINE__], // @phpstan-ignore-line argument.type
            ),
        ]);
    }
}
