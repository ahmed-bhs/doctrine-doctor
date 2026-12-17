<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Template;

use AhmedBhs\DoctrineDoctor\Template\CodeExcerpt;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CodeExcerptTest extends TestCase
{
    private const string REPOSITORY = <<<'PHP'
        <?php
        class EventRepository
        {
            public function search(array $ids): array
            {
                $other = $this->createQueryBuilder('o')
                    ->leftJoin('o.ignored', 'x');

                $qb = $this->base();
                if ([] !== $ids) {
                    $qb
                        ->leftJoin('e.domain', 'd')
                        ->andWhere('d IN (:ids)');
                }
                $this->onlyActive($qb);
                $names = join(',', $ids);
                $query = $qb->getQuery();



                return $query->getResult();
            }

            private function base(): QueryBuilder
            {
                return $this->createQueryBuilder('e')
                    ->innerJoin('e.customer', 'h');
            }

            private function onlyActive(QueryBuilder $builder): void
            {
                $builder->join('e.status', 's');
            }

            private function unrelated(): void
            {
                $this->createQueryBuilder('u')->join('u.never', 'n');
            }

            public function raw(): array
            {
                $sql = 'SELECT 1 FROM a';
                $sql .= ' LEFT JOIN b ON b.a_id = a.id';

                return $this->connection->executeQuery($sql)->fetchAllAssociative();
            }
        }
        PHP;

    private string $file = '';

    protected function tearDown(): void
    {
        if ('' !== $this->file) {
            unlink($this->file);
        }
    }

    #[Test]
    public function it_underlines_the_exact_call_that_runs_the_query(): void
    {
        $html = $this->render(self::REPOSITORY, 'return $query->getResult()', 'getResult', 'Slow Query');

        self::assertMatchesRegularExpression('#<li value="21" class="selected"><code>.*-&gt;<u>getResult\(\)</u>;</code><small>Runs the query</small></li>#', $html);
        self::assertStringNotContainsString('dd-code-cause', $html);
    }

    #[Test]
    public function it_finds_the_joins_of_the_query_through_variables_and_methods(): void
    {
        $causes = $this->causes(self::REPOSITORY, 'return $query->getResult()', 'getResult', 'Too Many JOINs in Single Query (6 tables)');

        self::assertSame(["->leftJoin('e.domain', 'd')", "->innerJoin('e.customer', 'h');", "\$builder->join('e.status', 's');"], $causes);
    }

    #[Test]
    public function it_shows_only_the_join_the_finding_is_about(): void
    {
        $code = <<<'PHP'
            <?php
            function report($em) {
                return $em->createQueryBuilder()
                    ->leftJoin('c.author', 'a')
                    ->leftJoin('c.post', 'p')
                    ->leftJoin('p.author', 'b')
                    ->getQuery()
                    ->getResult();
            }
            PHP;
        $causes = fn (array $joins): array => $this->causes($code, '->getResult()', 'getResult', 'Unused JOIN Detected', $joins);

        self::assertSame(["->leftJoin('c.author', 'a')"], $causes([['names' => ['author', 'users'], 'parent' => null]]));
        self::assertSame(["->leftJoin('p.author', 'b')"], $causes([['names' => ['author', 'users'], 'parent' => 'post']]));
        self::assertCount(3, $causes([['names' => ['unknown'], 'parent' => null]]), 'Not found: no join is singled out.');
    }

    #[Test]
    public function it_shows_the_filters_for_a_finding_about_a_condition(): void
    {
        self::assertSame(["->andWhere('d IN (:ids)');"], $this->causes(self::REPOSITORY, 'return $query->getResult()', 'getResult', 'LIKE With Leading Wildcard'));
    }

    #[Test]
    public function it_shows_only_the_like_filter_for_a_finding_about_like(): void
    {
        $code = <<<'PHP'
            <?php
            $users = $this->createQueryBuilder('u')
                ->where('u.enabled = true')
                ->andWhere('u.roles LIKE :role')
                ->andWhere('u.group = :group')
                ->getQuery()
                ->getResult();
            PHP;

        self::assertSame(["->andWhere('u.roles LIKE :role')"], $this->causes($code, '->getResult()', 'getResult', 'LIKE Pattern Prevents Index Usage (5.19ms)'));
    }

    #[Test]
    public function it_follows_the_variable_that_holds_the_sql(): void
    {
        self::assertSame(["\$sql .= ' LEFT JOIN b ON b.a_id = a.id';"], $this->causes(self::REPOSITORY, 'executeQuery($sql)', 'executeQuery', 'Unused JOIN Detected'));
    }

    #[Test]
    public function it_includes_a_subquery_and_a_join_added_by_another_class_method(): void
    {
        $code = <<<'PHP'
            <?php
            class UserRepository extends Base
            {
                public function outside(): array
                {
                    $not = $this->createQueryBuilder('n')
                        ->leftJoin('n.customer', 'h');
                    $qb = $this->createQueryBuilder('u')
                        ->where('u.id NOT IN (' . $not->getDQL() . ')');
                    $alias = $this->addJoinOnce($qb, 'u.group');

                    return $qb->getQuery()->getResult();
                }
            }
            PHP;

        self::assertSame(
            ["->leftJoin('n.customer', 'h');", "\$alias = \$this->addJoinOnce(\$qb, 'u.group');"],
            $this->causes($code, '->getResult()', 'getResult', 'Too Many JOINs in Single Query (6 tables)'),
        );
    }

    #[Test]
    public function it_leaves_out_the_previous_query_of_a_reused_variable(): void
    {
        $code = <<<'PHP'
            <?php
            function report($em) {
                $qb = $em->createQueryBuilder()
                    ->join('a.first', 'f');
                $qb->getQuery()->getArrayResult();
                $qb = $em->createQueryBuilder()
                    ->join('b.second', 's');

                return $qb->getQuery()->getResult();
            }
            PHP;

        self::assertSame(["->join('b.second', 's');"], $this->causes($code, '->getResult()', 'getResult', 'Too Many JOINs in Single Query (6 tables)'));
    }

    #[Test]
    public function it_underlines_the_call_only_not_the_rest_of_the_line(): void
    {
        $code = "<?php\nforeach (\$query->getQuery()->getResult() as \$user) {\n}\n";
        $html = $this->render($code, 'foreach', 'getResult', 'Slow Query');

        self::assertStringContainsString('<u>getResult()</u> as', html_entity_decode(strip_tags($html, '<u>'), ENT_QUOTES));
    }

    #[Test]
    public function it_underlines_to_the_end_of_the_line_a_call_that_goes_on(): void
    {
        $code = "<?php\n\$rows = \$repository->findBy(\n    ['enabled' => true],\n);\n";
        $html = $this->render($code, '$rows', 'findBy', 'Slow Query');

        self::assertStringContainsString('<u>findBy(</u>', html_entity_decode(strip_tags($html, '<u>'), ENT_QUOTES));
    }

    #[Test]
    public function it_underlines_a_magic_finder_reached_through_call(): void
    {
        $code = "<?php\n\$report = \$em->getRepository(Report::class)->findOneByToken(\$token);\n";
        $html = $this->render($code, '$report', '__call', 'Slow Query');

        self::assertStringContainsString('<u>findOneByToken($token)</u>;', html_entity_decode(strip_tags($html, '<u>'), ENT_QUOTES));
    }

    #[Test]
    public function it_underlines_a_count_that_loads_a_collection(): void
    {
        $code = "<?php\nreturn 0 < count(\$this->acts) ? 'a' : '';\n";
        $html = $this->render($code, 'return', 'count', 'Lazy Loading');

        self::assertStringContainsString('<u>count($this->acts)</u> ?', html_entity_decode(strip_tags($html, '<u>'), ENT_QUOTES));
    }

    #[Test]
    public function it_shows_the_loop_that_repeats_a_query(): void
    {
        $code = <<<'PHP'
            <?php
            foreach ($done as $item) {
                $item->close();
            }
            foreach ($orders as $order) {
                $a = 1;
                $b = 2;
                $c = 3;
                echo $order->getCustomer()->getName();
            }
            PHP;

        self::assertSame(['foreach ($orders as $order) {'], $this->causes($code, 'getCustomer', 'getName', 'N+1 Query Detected: 12 queries'));
    }

    #[Test]
    public function it_shows_the_call_that_runs_a_callback_for_each_element(): void
    {
        $code = <<<'PHP'
            <?php
            return $collection->map(function ($item) use ($user) {
                $a = 1;
                return $this->repository->findOneBy(['user' => $user, 'hospital' => $item]);
            });
            PHP;

        self::assertSame(['return $collection->map(function ($item) use ($user) {'], $this->causes($code, 'findOneBy', 'findOneBy', 'N+1 Query Detected: 7 queries'));
    }

    #[Test]
    public function it_shows_the_form_option_whose_callback_runs_for_each_choice(): void
    {
        $code = <<<'PHP'
            <?php
            $builder->add('roles', EntityType::class, [
                'choices' => $roles,
                'choice_label' => function (Role $role) {
                    return $role->getAppRole()->getAppName();
                },
            ]);
            PHP;
        $html = $this->render($code, 'getAppName', 'getAppName', 'N+1 Query Detected: 14 queries');

        self::assertMatchesRegularExpression("#<li value=\"4\" class=\"dd-code-cause\"><code>.*choice_label.*</code><small>Called for each choice</small>#", $html);
    }

    #[Test]
    public function it_shows_the_loop_of_a_twig_template_and_escapes_its_code(): void
    {
        $twig = "{% for order in orders %}\n{% for x in y %}{% endfor %}\n<b>\n<i>\n{{ order.customer.name }}\n{% endfor %}";
        $html = $this->render($twig, 'order.customer', null, 'N+1 Query Detected: 12 queries', '.html.twig');

        self::assertStringContainsString('<li value="1" class="dd-code-cause">', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
    }

    #[Test]
    public function it_shows_nothing_for_a_line_or_file_that_is_gone(): void
    {
        self::assertSame([], new CodeExcerpt()->render([['file' => '/nowhere.php', 'line' => 3, 'method' => null, 'call' => null, 'app' => true]], '', [], true));
        self::assertSame('', $this->render("<?php\n", '<?php', null, '', '.php', 99));
    }

    /**
     * @param list<array{names: list<string>, parent: ?string, alias?: string}> $joins
     * @return list<string>
     */
    private function causes(string $code, string $at, ?string $call, string $title, array $joins = []): array
    {
        preg_match_all('#class="dd-code-cause"><code>(.*?)</code>#', $this->render($code, $at, $call, $title, joins: $joins), $matches);

        return array_map(static fn (string $line): string => trim(html_entity_decode(strip_tags($line), ENT_QUOTES)), $matches[1]);
    }

    /**
     * @param list<array{names: list<string>, parent: ?string, alias?: string}> $joins
     */
    private function render(string $code, string $at, ?string $call, string $title, string $extension = '.php', int $shift = 0, array $joins = []): string
    {
        $this->file = sys_get_temp_dir() . '/dd_excerpt_' . uniqid() . $extension;
        file_put_contents($this->file, $code);

        $line = substr_count($code, "\n", 0, (int) strpos($code, $at)) + 1 + $shift;
        $frame = ['file' => $this->file, 'line' => $line, 'method' => null, 'call' => $call, 'app' => true];

        return new CodeExcerpt()->render([$frame], $title, $joins, true)[0][0]['html'] ?? '';
    }
}
