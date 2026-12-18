<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CollectionJoinDetector;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Analyzer\Performance\CartesianProductAnalyzer;
use AhmedBhs\DoctrineDoctor\Factory\IssueFactory;
use AhmedBhs\DoctrineDoctor\Factory\SuggestionFactory;
use AhmedBhs\DoctrineDoctor\Template\Renderer\InMemoryTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\CartesianFetchJoinTest\Conference;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use AhmedBhs\DoctrineDoctor\Tests\Support\QueryDataBuilder;
use AhmedBhs\DoctrineDoctor\ValueObject\IssueType;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CartesianProductAnalyzerTest extends TestCase
{
    private CartesianProductAnalyzer $analyzer;

    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $renderer = new InMemoryTemplateRenderer();
        $suggestionFactory = new SuggestionFactory($renderer);
        $issueFactory = new IssueFactory();
        $sqlExtractor = new SqlStructureExtractor();
        $this->entityManager = PlatformAnalyzerTestHelper::createTestEntityManager();
        $collectionJoinDetector = new CollectionJoinDetector($this->entityManager, $sqlExtractor);

        $this->analyzer = new CartesianProductAnalyzer(
            $issueFactory,
            $suggestionFactory,
            $sqlExtractor,
            $collectionJoinDetector,
        );
    }

    #[Test]
    public function it_returns_empty_collection_when_no_issues(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT * FROM users WHERE id = 1')
            ->addQuery('SELECT name, email FROM products')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        self::assertCount(0, $issues);
    }

    #[Test]
    public function it_ignores_single_collection_join(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, o1_.id FROM users u0_ ' .
                'LEFT JOIN orders o1_ ON u0_.id = o1_.user_id')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        self::assertCount(0, $issues);
    }

    #[Test]
    public function it_detects_multiple_collection_joins(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, o1_.id, bp2_.id FROM users u0_ ' .
                'LEFT JOIN orders o1_ ON u0_.id = o1_.user_id ' .
                'LEFT JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        $issuesArray = $issues->toArray();
        self::assertCount(1, $issuesArray);

        $issue = $issuesArray[0];
        self::assertStringContainsString('Cartesian Product', $issue->getTitle());
        self::assertStringContainsString('2 collection JOINs', $issue->getTitle());
        self::assertStringContainsString('2 collections', $issue->getDescription());
    }

    #[Test]
    public function it_ignores_non_select_queries(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('INSERT INTO logs (message) VALUES ("test")')
            ->addQuery('UPDATE users SET name = "test"')
            ->addQuery('DELETE FROM temp_data')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        self::assertCount(0, $issues);
    }

    #[Test]
    public function it_ignores_non_collection_joins(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT o0_.id, u1_.id FROM orders o0_ ' .
                'LEFT JOIN users u1_ ON o0_.user_id = u1_.id ' .
                'LEFT JOIN blog_posts bp2_ ON bp2_.author_id = u1_.id')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        $issuesArray = $issues->toArray();
        $cartesianIssues = array_filter($issuesArray, static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product'));

        self::assertCount(0, $cartesianIssues);
    }

    #[Test]
    public function it_provides_suggestion_with_multi_step_hydration(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, o1_.id, bp2_.id FROM users u0_ ' .
                'LEFT JOIN orders o1_ ON u0_.id = o1_.user_id ' .
                'LEFT JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        $issuesArray = $issues->toArray();
        self::assertGreaterThan(0, count($issuesArray));

        $issue = $issuesArray[0];
        self::assertNotNull($issue->getSuggestion());
    }

    #[Test]
    public function it_deduplicates_same_pattern(): void
    {
        $sql = 'SELECT u0_.id, o1_.id, bp2_.id FROM users u0_ ' .
            'LEFT JOIN orders o1_ ON u0_.id = o1_.user_id ' .
            'LEFT JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id';

        $queries = QueryDataBuilder::create()
            ->addQuery($sql)
            ->addQuery($sql)
            ->addQuery($sql)
            ->build();

        $issues = $this->analyzer->analyze($queries);

        $issuesArray = $issues->toArray();
        $cartesianIssues = array_filter($issuesArray, static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product'));

        self::assertCount(1, $cartesianIssues);
    }

    #[Test]
    public function it_sets_critical_severity(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, o1_.id, bp2_.id FROM users u0_ ' .
                'LEFT JOIN orders o1_ ON u0_.id = o1_.user_id ' .
                'LEFT JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        $issuesArray = $issues->toArray();
        self::assertGreaterThan(0, count($issuesArray));

        $issue = $issuesArray[0];
        self::assertEquals('critical', $issue->getSeverity()->value);
    }

    #[Test]
    public function it_has_correct_name_and_description(): void
    {
        self::assertEquals('Cartesian Product Analyzer', $this->analyzer->getName());
        self::assertStringContainsString('cartesian product', strtolower($this->analyzer->getDescription()));
    }

    #[Test]
    public function it_ignores_inner_joins_used_only_to_filter(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, u0_.name FROM users u0_ ' .
                'INNER JOIN orders o1_ ON u0_.id = o1_.user_id ' .
                'INNER JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id ' .
                'WHERE o1_.total > 100 AND bp2_.published = 1')
            ->build();

        $issues = $this->analyzer->analyze($queries);

        $issuesArray = $issues->toArray();
        $cartesianIssues = array_filter($issuesArray, static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product'));

        self::assertCount(0, $cartesianIssues);
    }

    #[Test]
    public function it_detects_collections_fetched_with_inner_joins(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, o1_.id, bp2_.id FROM users u0_ ' .
                'INNER JOIN orders o1_ ON u0_.id = o1_.user_id ' .
                'INNER JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id')
            ->build();

        $issues = $this->analyzer->analyze($queries)->toArray();

        self::assertCount(1, $issues);
        self::assertSame(IssueType::CARTESIAN_PRODUCT->value, $issues[0]->getType());
    }

    #[Test]
    public function it_detects_one_collection_fetched_with_an_inner_join_and_one_with_a_left_join(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT u0_.id, o1_.id, bp2_.id FROM users u0_ ' .
                'INNER JOIN orders o1_ ON u0_.id = o1_.user_id ' .
                'LEFT JOIN blog_posts bp2_ ON u0_.id = bp2_.author_id')
            ->build();

        self::assertCount(1, $this->analyzer->analyze($queries));
    }

    #[Test]
    public function it_leaves_a_chain_of_collections_where_each_row_appears_once(): void
    {
        // Each post carries its own comments: the rows add up, nothing is multiplied.
        $chain = $this->entityManager->createQueryBuilder()
            ->select('u, post, comment')
            ->from(\AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\User::class, 'u')
            ->leftJoin('u.posts', 'post')
            ->leftJoin('post.comments', 'comment')
            ->getQuery()
            ->getSQL();
        self::assertIsString($chain);
        self::assertCount(0, $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($chain)->build())->toArray());

        // A second collection of the user next to the chain multiplies the rows again.
        $siblings = $this->entityManager->createQueryBuilder()
            ->select('u, post, comment, ord')
            ->from(\AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\User::class, 'u')
            ->leftJoin('u.posts', 'post')
            ->leftJoin('post.comments', 'comment')
            ->leftJoin('u.orders', 'ord')
            ->getQuery()
            ->getSQL();
        self::assertIsString($siblings);
        self::assertCount(1, $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($siblings)->build())->toArray());
    }

    #[Test]
    public function it_detects_many_to_many_collections_fetched_with_inner_joins(): void
    {
        $sql = $this->entityManager->createQueryBuilder()
            ->select('c, speaker, sponsor')
            ->from(Conference::class, 'c')
            ->join('c.speakers', 'speaker')
            ->join('c.sponsors', 'sponsor')
            ->getQuery()
            ->getSQL();
        self::assertIsString($sql);

        $issues = $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql)->build())->toArray();

        self::assertCount(1, $issues);
        self::assertSame(IssueType::CARTESIAN_PRODUCT->value, $issues[0]->getType());
    }

    #[Test]
    public function its_suggested_code_uses_the_entity_and_the_associations_of_the_application(): void
    {
        $sql = $this->entityManager->createQueryBuilder()
            ->select('c, speaker, sponsor')
            ->from(Conference::class, 'c')
            ->leftJoin('c.speakers', 'speaker')
            ->leftJoin('c.sponsors', 'sponsor')
            ->getQuery()
            ->getSQL();
        self::assertIsString($sql);

        $analyzer = new CartesianProductAnalyzer(
            new IssueFactory(),
            new SuggestionFactory(new PhpTemplateRenderer(\dirname(__DIR__, 2) . '/src/Template/Suggestions', new NullLogger())),
            new SqlStructureExtractor(),
            new CollectionJoinDetector($this->entityManager, new SqlStructureExtractor()),
        );
        $issues = $analyzer->analyze(QueryDataBuilder::create()->addQuery($sql)->build())->toArray();
        $code = $issues[0]->getSuggestion()?->getCode() ?? '';

        self::assertStringContainsString(sprintf('FROM %s c', Conference::class), $code);
        self::assertStringContainsString('c.speakers', $code);
        self::assertStringContainsString('c.sponsors', $code);
        self::assertStringNotContainsString('c.cfj_', $code, 'A table name is never shown as an association.');
    }

    #[Test]
    public function it_accepts_many_to_many_collections_fetched_in_separate_queries(): void
    {
        $builder = QueryDataBuilder::create();
        foreach (['speakers', 'sponsors'] as $collection) {
            $sql = $this->entityManager->createQueryBuilder()
                ->select('c, item')
                ->from(Conference::class, 'c')
                ->join(sprintf('c.%s', $collection), 'item')
                ->getQuery()
                ->getSQL();
            self::assertIsString($sql);
            $builder->addQuery($sql);
        }

        self::assertCount(0, $this->analyzer->analyze($builder->build()));
    }

    #[Test]
    public function it_detects_cartesian_product_risk_from_n1_collections(): void
    {
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 5; $i++) {
            $builder->addQuery(
                'SELECT k0_.id, k0_.name FROM keyword k0_ ' .
                'INNER JOIN resource_keyword rk1_ ON k0_.id = rk1_.keyword_id ' .
                'WHERE rk1_.resource_id = ?',
            );
            $builder->addQuery(
                'SELECT t0_.id, t0_.name FROM topic t0_ ' .
                'INNER JOIN resource_topic rt1_ ON t0_.id = rt1_.topic_id ' .
                'WHERE rt1_.resource_id = ?',
            );
            $builder->addQuery(
                'SELECT o0_.id, o0_.name FROM organization o0_ ' .
                'INNER JOIN resource_organization ro1_ ON o0_.id = ro1_.organization_id ' .
                'WHERE ro1_.resource_id = ?',
            );
        }

        $issues = $this->analyzer->analyze($builder->build());

        $issuesArray = $issues->toArray();
        $riskIssues = array_filter(
            $issuesArray,
            static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product Risk'),
        );

        self::assertCount(1, $riskIssues);

        $issue = array_values($riskIssues)[0];
        self::assertStringContainsString('3 Collections', $issue->getTitle());
        self::assertStringContainsString('resource', $issue->getTitle());
        self::assertStringContainsString('3 collections', $issue->getDescription());
        self::assertEquals('warning', $issue->getSeverity()->value);
        self::assertNotNull($issue->getSuggestion());
    }

    #[Test]
    public function it_ignores_n1_collections_below_threshold(): void
    {
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 2; $i++) {
            $builder->addQuery(
                'SELECT k0_.id FROM keyword k0_ ' .
                'INNER JOIN resource_keyword rk1_ ON k0_.id = rk1_.keyword_id ' .
                'WHERE rk1_.resource_id = ?',
            );
            $builder->addQuery(
                'SELECT t0_.id FROM topic t0_ ' .
                'INNER JOIN resource_topic rt1_ ON t0_.id = rt1_.topic_id ' .
                'WHERE rt1_.resource_id = ?',
            );
        }

        $issues = $this->analyzer->analyze($builder->build());

        $issuesArray = $issues->toArray();
        $riskIssues = array_filter(
            $issuesArray,
            static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product Risk'),
        );

        self::assertCount(0, $riskIssues);
    }

    #[Test]
    public function it_ignores_single_collection_n1_group(): void
    {
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 5; $i++) {
            $builder->addQuery(
                'SELECT k0_.id FROM keyword k0_ ' .
                'INNER JOIN resource_keyword rk1_ ON k0_.id = rk1_.keyword_id ' .
                'WHERE rk1_.resource_id = ?',
            );
        }

        $issues = $this->analyzer->analyze($builder->build());

        $issuesArray = $issues->toArray();
        $riskIssues = array_filter(
            $issuesArray,
            static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product Risk'),
        );

        self::assertCount(0, $riskIssues);
    }

    #[Test]
    public function it_detects_risk_from_simple_where_pattern(): void
    {
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 4; $i++) {
            $builder->addQuery(
                'SELECT t0_.id, t0_.content FROM keyword_translation t0_ WHERE t0_.translatable_id = ?',
            );
            $builder->addQuery(
                'SELECT t0_.id, t0_.content FROM topic_translation t0_ WHERE t0_.translatable_id = ?',
            );
        }

        $issues = $this->analyzer->analyze($builder->build());

        $issuesArray = $issues->toArray();
        $riskIssues = array_filter(
            $issuesArray,
            static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product Risk'),
        );

        self::assertCount(1, $riskIssues);

        $issue = array_values($riskIssues)[0];
        self::assertStringContainsString('2 Collections', $issue->getTitle());
        self::assertStringContainsString('translatable', $issue->getTitle());
    }

    #[Test]
    public function it_detects_risk_with_custom_threshold(): void
    {
        $renderer = new InMemoryTemplateRenderer();
        $suggestionFactory = new SuggestionFactory($renderer);
        $issueFactory = new IssueFactory();
        $sqlExtractor = new SqlStructureExtractor();
        $entityManager = PlatformAnalyzerTestHelper::createTestEntityManager();
        $collectionJoinDetector = new CollectionJoinDetector($entityManager, $sqlExtractor);

        $analyzer = new CartesianProductAnalyzer(
            $issueFactory,
            $suggestionFactory,
            $sqlExtractor,
            $collectionJoinDetector,
            n1CollectionThreshold: 2,
        );

        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 2; $i++) {
            $builder->addQuery(
                'SELECT k0_.id FROM keyword k0_ ' .
                'INNER JOIN resource_keyword rk1_ ON k0_.id = rk1_.keyword_id ' .
                'WHERE rk1_.resource_id = ?',
            );
            $builder->addQuery(
                'SELECT t0_.id FROM topic t0_ ' .
                'INNER JOIN resource_topic rt1_ ON t0_.id = rt1_.topic_id ' .
                'WHERE rt1_.resource_id = ?',
            );
        }

        $issues = $analyzer->analyze($builder->build());

        $issuesArray = $issues->toArray();
        $riskIssues = array_filter(
            $issuesArray,
            static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product Risk'),
        );

        self::assertCount(1, $riskIssues);
    }

    #[Test]
    public function it_does_not_count_inverse_one_to_one_loads_as_collections(): void
    {
        $frames = [['class' => \Doctrine\ORM\Persisters\Entity\BasicEntityPersister::class, 'function' => 'loadOneToOneEntity']];
        $builder = QueryDataBuilder::create();
        for ($i = 0; $i < 10; ++$i) {
            $builder->addQueryWithBacktrace('SELECT t0.id FROM shop_user t0 WHERE t0.customer_id = ?', $frames);
            $builder->addQueryWithBacktrace('SELECT t0.id FROM loyalty_account t0 WHERE t0.customer_id = ?', $frames);
        }

        $risks = array_filter(
            $this->analyzer->analyze($builder->build())->toArray(),
            static fn ($issue) => str_contains((string) $issue->getTitle(), 'Cartesian Product Risk'),
        );

        self::assertCount(0, $risks);
    }

    #[Test]
    public function it_does_not_count_a_one_to_one_join_as_a_collection(): void
    {
        $queries = QueryDataBuilder::create()
            ->addQuery('SELECT o0_.id, c1_.id, p2_.id FROM oto_countries o0_ ' .
                'LEFT JOIN oto_capital_cities c1_ ON o0_.id = c1_.country_id ' .
                'LEFT JOIN oto_capital_cities p2_ ON o0_.id = p2_.country_id')
            ->build();

        self::assertCount(0, $this->analyzer->analyze($queries));
    }

    #[Test]
    public function a_translation_filtered_on_its_locale_does_not_multiply_rows(): void
    {
        $sql = 'SELECT a0_.id, t1_.id, c2_.id FROM ct_article a0_ '
            . 'LEFT JOIN ct_article_translation t1_ ON a0_.id = t1_.translatable_id '
            . 'LEFT JOIN ct_article_comment c2_ ON a0_.id = c2_.article_id';

        self::assertCount(1, $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql)->build()));
        self::assertCount(0, $this->analyzer->analyze(QueryDataBuilder::create()->addQuery($sql . ' WHERE t1_.locale = ?')->build()));
    }

    #[Test]
    public function mapped_translations_of_different_entities_are_not_one_parent(): void
    {
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 5; ++$i) {
            $builder->addQuery('SELECT t0_.id FROM ct_article_translation t0_ WHERE t0_.translatable_id = ?');
            $builder->addQuery('SELECT c0_.id FROM ct_article_comment c0_ WHERE c0_.article_id = ?');
        }

        $titles = array_map(static fn ($issue): string => $issue->getTitle(), $this->analyzer->analyze($builder->build())->toArray());

        self::assertContains('Cartesian Product Risk: 2 Collections on Article', $titles);
    }

    #[Test]
    public function a_one_to_one_loaded_in_a_loop_is_not_a_collection_of_the_parent(): void
    {
        $sqlExtractor = new SqlStructureExtractor();
        $entityManager = PlatformAnalyzerTestHelper::createTestEntityManager([__DIR__ . '/../Fixtures/Entity/OneToOneInverseSideTest']);
        $analyzer = new CartesianProductAnalyzer(
            new IssueFactory(),
            new SuggestionFactory(new InMemoryTemplateRenderer()),
            $sqlExtractor,
            new CollectionJoinDetector($entityManager, $sqlExtractor),
        );
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 5; ++$i) {
            $builder->addQuery('SELECT t0.id FROM oto_provinces t0 WHERE t0.country_id = ?');
            $builder->addQuery('SELECT t0.id FROM oto_capital_cities t0 WHERE t0.country_id = ?');
        }

        self::assertSame([], $this->riskTitles($analyzer->analyze($builder->build())->toArray()));
    }

    #[Test]
    public function a_single_row_fetch_in_a_loop_is_not_a_collection_load(): void
    {
        // findOneBy() in a loop: one row each time, fetch-joining would not multiply anything.
        $builder = QueryDataBuilder::create();
        for ($i = 1; $i <= 5; ++$i) {
            $builder->addQuery('SELECT t0.id FROM dicom_folder t0 WHERE t0.hospital_id = ? AND t0.accession_number = ? LIMIT 1');
            $builder->addQuery('SELECT t0.id FROM planning_event t0 WHERE t0.hospital_id = ? AND t0.date = ? LIMIT 1');
        }

        self::assertSame([], $this->riskTitles($this->analyzer->analyze($builder->build())->toArray()));
    }

    /**
     * @param array<\AhmedBhs\DoctrineDoctor\Issue\IssueInterface> $issues
     * @return list<string>
     */
    private function riskTitles(array $issues): array
    {
        return array_values(array_filter(
            array_map(static fn ($issue): string => (string) $issue->getTitle(), $issues),
            static fn (string $title): bool => str_contains($title, 'Cartesian Product Risk'),
        ));
    }
}
