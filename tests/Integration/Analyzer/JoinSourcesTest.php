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
use AhmedBhs\DoctrineDoctor\Analyzer\Parser\SqlStructureExtractor;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\BlogPost;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\Category;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\Entity\Comment;
use AhmedBhs\DoctrineDoctor\Tests\Integration\PlatformAnalyzerTestHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The SQL is the one Doctrine generates: the association read back from it must be the one written in DQL.
 */
final class JoinSourcesTest extends TestCase
{
    #[Test]
    #[DataProvider('joins')]
    public function it_finds_the_association_behind_a_join(string $dql, int $join, string $field, ?string $parent): void
    {
        $entityManager = PlatformAnalyzerTestHelper::createTestEntityManager();
        $sql = $entityManager->createQuery($dql)->getSQL();
        self::assertIsString($sql);
        preg_match_all('/JOIN \w+ (\w+)/', $sql, $aliases);

        $sources = new CollectionJoinDetector($entityManager, new SqlStructureExtractor())->joinSources($sql, [$aliases[1][$join]]);

        self::assertCount(1, $sources);
        self::assertSame($field, $sources[0]['names'][0]);
        self::assertSame($parent, $sources[0]['parent']);
    }

    /**
     * @return iterable<string, array{string, int, string, ?string}>
     */
    public static function joins(): iterable
    {
        yield 'to one' => ['SELECT c FROM ' . Comment::class . ' c LEFT JOIN c.post p', 0, 'post', null];
        yield 'to many' => ['SELECT p FROM ' . BlogPost::class . ' p LEFT JOIN p.comments c', 0, 'comments', null];
        yield 'same table joined twice, first' => ['SELECT c FROM ' . Comment::class . ' c LEFT JOIN c.author a LEFT JOIN c.post p LEFT JOIN p.author b', 0, 'author', null];
        yield 'same table joined twice, second' => ['SELECT c FROM ' . Comment::class . ' c LEFT JOIN c.author a LEFT JOIN c.post p LEFT JOIN p.author b', 2, 'author', 'post'];
        yield 'self reference, owning side' => ['SELECT c FROM ' . Category::class . ' c LEFT JOIN c.parent p', 0, 'parent', null];
        yield 'self reference, inverse side' => ['SELECT c FROM ' . Category::class . ' c LEFT JOIN c.children p', 0, 'children', null];
    }
}
