<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Integration\Analyzer;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CollectionJoinDetector;
use AhmedBhs\DoctrineDoctor\Analyzer\Helper\FetchJoinCode;
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\DTO\QueryData;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\BlogPost;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\Order;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\User;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FetchJoinCodeTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    private FetchJoinCode $fetchJoinCode;

    protected function setUp(): void
    {
        $this->entityManager = PlatformAnalyzerTestHelper::createTestEntityManager();
        $extractor = new SqlStructureExtractor();
        $this->fetchJoinCode = new FetchJoinCode($this->entityManager, $extractor, new CollectionJoinDetector($this->entityManager, $extractor));
    }

    #[Test]
    public function it_moves_a_collection_to_its_own_query(): void
    {
        $code = (string) $this->fetchJoinCode->withoutCollections($this->sql('SELECT p, a, c FROM ' . BlogPost::class . ' p JOIN p.author a LEFT JOIN p.comments c WHERE a.id = 1'));

        [, $after] = explode('// After', $code);
        [$main, $collection] = explode('// Then', $after);
        self::assertStringContainsString("->innerJoin('b.author', 'a')->addSelect('a')", $main);
        self::assertStringNotContainsString('comments', $main);
        self::assertStringContainsString("->leftJoin('b.comments', 'c')->addSelect('c')", $collection);
        self::assertStringContainsString("->where('b IN (:ids)')->setParameter('ids', \$blogPosts)", $collection);
    }

    #[Test]
    public function it_does_not_move_a_collection_that_filters_the_query(): void
    {
        $code = (string) $this->fetchJoinCode->withoutCollections($this->sql('SELECT p, c FROM ' . BlogPost::class . ' p LEFT JOIN p.comments c WHERE c.id = 1'));

        self::assertStringNotContainsString('// After', $code);
        self::assertStringContainsString("->leftJoin('b.comments', 'c')", $code);
    }

    #[Test]
    public function it_gives_up_on_a_join_that_is_not_an_association(): void
    {
        self::assertNull($this->fetchJoinCode->withoutCollections('SELECT p.id FROM blog_posts p LEFT JOIN unknown u ON u.a = p.b'));
    }

    #[Test]
    public function it_names_the_associations_read_in_the_calling_code(): void
    {
        $found = $this->lazyLoads('return $this->user->getName();', Order::class);

        self::assertNotNull($found);
        self::assertSame('Order.user', $found['relation']);
        self::assertStringContainsString("createQueryBuilder('o')\n    ->leftJoin('o.user', 'u')->addSelect('u')", $found['code']);
    }

    #[Test]
    public function it_does_not_guess_between_several_entities(): void
    {
        self::assertNull($this->lazyLoads('$name = $item->getAuthor()->getName();'));
        self::assertNull($this->lazyLoads('$name = $user->getName();'));
    }

    #[Test]
    public function it_names_the_association_read_in_a_twig_template(): void
    {
        self::assertSame('Comment.author', $this->twigLazyLoad("{% for comment in list %}\n{{ comment.author.name }}", 'getName'));
        self::assertSame('Comment.author', $this->twigLazyLoad("{% for comment in list %}\n{{ comment.author }}", '__toString'));
        self::assertSame('Comment.post', $this->twigLazyLoad("{% for line in article.comments %}\n{{ line.post.title }}", 'getTitle', 'blog_posts', BlogPost::class));
        self::assertNull($this->twigLazyLoad("{% for item in list %}\n{{ item.author.name }}", 'getName'));
        self::assertNull($this->twigLazyLoad("{% for comment in post.comments %}\n{{ author.name }}", 'getName'));
    }

    #[Test]
    public function it_names_the_collection_loaded_for_each_owner(): void
    {
        $manyToMany = $this->fetchJoinCode->forCollection('SELECT t0.id AS id_1 FROM users t0 INNER JOIN course_teachers ON t0.id = course_teachers.user_id WHERE course_teachers.coursewithmultiplecollections_id = ?');
        self::assertNotNull($manyToMany);
        self::assertSame(['CourseWithMultipleCollections', 'teachers', 'User'], [$manyToMany['entity'], $manyToMany['field'], $manyToMany['target']]);

        $oneToMany = $this->fetchJoinCode->forCollection('SELECT t0.id AS id_1 FROM blog_posts t0 WHERE t0.author_id = ?');
        self::assertNotNull($oneToMany);
        self::assertStringContainsString("->leftJoin('u.posts', 'p')->addSelect('p')\n    ->where('u IN (:ids)')->setParameter('ids', \$users)", $oneToMany['code']);

        self::assertNull($this->fetchJoinCode->forCollection('SELECT t0.id AS id_1 FROM users t0 WHERE t0.email = ?'));
    }

    /**
     * @return array{relation: string, code: string}|null
     */
    private function lazyLoads(string $line, string $caller = 'App\Normalizer'): ?array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'dd_');
        file_put_contents($file, "<?php\n" . $line);

        try {
            return $this->fetchJoinCode->forLazyLoads(['users' => [QueryData::fromArray(['sql' => 'SELECT t0.id AS id_1 FROM users t0 WHERE t0.id = ?', 'backtrace' => [
                ['file' => '/app/vendor/doctrine/orm/src/Proxy/ProxyFactory.php', 'line' => 1, 'class' => \Doctrine\ORM\Persisters\Entity\BasicEntityPersister::class, 'function' => 'loadById'],
                ['file' => '/app/src/Entity/User.php', 'line' => 9, 'class' => \Doctrine\ORM\Proxy\ProxyFactory::class, 'function' => '{closure}'],
                ['file' => $file, 'line' => 2, 'class' => User::class, 'function' => 'getName'],
                ['file' => '/app/src/Controller/A.php', 'line' => 9, 'class' => $caller, 'function' => 'normalize'],
            ]])]]);
        } finally {
            unlink($file);
        }
    }

    private function twigLazyLoad(string $template, string $method, string $table = 'users', string $class = User::class): ?string
    {
        $source = (string) tempnam(sys_get_temp_dir(), 'dd_');
        $compiled = $source . '_twig.php';
        file_put_contents($source, $template);
        file_put_contents($compiled, "<?php\n// line 2\nyield 1;\nreturn new Source(\"\", \"a.html.twig\", \"{$source}\");");

        try {
            return $this->fetchJoinCode->forLazyLoads([$table => [QueryData::fromArray(['sql' => 'SELECT t0.id AS id_1 FROM t0 WHERE t0.id = ?', 'backtrace' => [
                ['file' => '/app/src/Entity/User.php', 'line' => 9, 'class' => 'Lazy', 'function' => 'load'],
                ['file' => '/app/vendor/twig/twig/src/Extension/CoreExtension.php', 'line' => 1, 'class' => $class, 'function' => $method],
                ['file' => $compiled, 'line' => 3, 'class' => \Twig\Extension\CoreExtension::class, 'function' => 'getAttribute'],
                ['file' => '/app/vendor/twig/twig/src/Template.php', 'line' => 1, 'class' => '__TwigTemplate_1', 'function' => 'doDisplay'],
            ]])]])['relation'] ?? null;
        } finally {
            unlink($source);
            unlink($compiled);
        }
    }

    private function sql(string $dql): string
    {
        $sql = $this->entityManager->createQuery($dql)->getSQL();
        self::assertIsString($sql);

        return $sql;
    }
}
