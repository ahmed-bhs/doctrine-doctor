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
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\QueryOrigin\InvoiceExport;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\QueryOrigin\InvoiceRepository;
use AhmedBhs\DoctrineDoctor\Tests\Fixtures\QueryOrigin\QueryRunner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A query built in another class than the one that runs it.
 */
final class QueryOriginTest extends TestCase
{
    #[Test]
    public function it_follows_an_injected_repository_and_a_service_that_receives_the_builder(): void
    {
        self::assertSame(
            [0 => ['InvoiceRepository' => ["->leftJoin('i.lines', 'l');"], 'CurrencyFilter' => ["\$query->join('i.currency', 'cur');"]]],
            $this->causes([[InvoiceExport::class, 'getArrayResult']]),
        );
    }

    #[Test]
    public function it_follows_the_repository_of_an_entity(): void
    {
        self::assertSame([0 => ['InvoiceRepository' => ["->leftJoin('i.lines', 'l');"]]], $this->causes([[InvoiceExport::class, 'getSingleResult']]));
    }

    #[Test]
    public function it_follows_a_trait(): void
    {
        self::assertSame([0 => ['CustomerJoin' => ["\$builder->leftJoin('i.customer', 'c');"]]], $this->causes([[InvoiceRepository::class, 'getResult']]));
    }

    #[Test]
    public function it_goes_back_to_the_caller_that_passes_the_builder(): void
    {
        self::assertSame([1 => ['InvoiceExport' => ["->join('i.payments', 'p');"]]], $this->causes([[QueryRunner::class, 'getResult'], [InvoiceExport::class, 'run']]));
    }

    #[Test]
    public function it_does_not_take_another_caller_for_the_one_that_passes_the_builder(): void
    {
        self::assertSame([], $this->causes([[QueryRunner::class, 'getResult'], [InvoiceExport::class, 'getArrayResult']]));
    }

    #[Test]
    public function it_leaves_a_closure_for_the_builder_it_uses(): void
    {
        self::assertSame([0 => ['InvoiceExport' => ["->join('i.seller', 's');"]]], $this->causes([[InvoiceExport::class, 'getOneOrNullResult']]));
    }

    /**
     * @param list<array{0: class-string, 1: string}> $calls class of each level of the trace, and the method it calls
     * @return array<int, array<string, list<string>>> lines shown as a cause, by level then class
     */
    private function causes(array $calls): array
    {
        $frames = [];
        foreach ($calls as [$class, $call]) {
            $file = (string) new \ReflectionClass($class)->getFileName();
            $code = (string) file_get_contents($file);
            $frames[] = ['file' => $file, 'line' => substr_count($code, "\n", 0, (int) strpos($code, '->' . $call . '(')) + 1, 'method' => null, 'call' => $call, 'app' => true];
        }

        $causes = [];
        foreach (new CodeExcerpt()->render($frames, 'Too Many JOINs in Single Query (6 tables)', [], true) as $level => $excerpts) {
            foreach ($excerpts as $excerpt) {
                preg_match_all('#class="dd-code-cause"><code>(.*?)</code>#', $excerpt['html'], $matches);
                foreach ($matches[1] as $line) {
                    $causes[$level][basename($excerpt['file'], '.php')][] = trim(html_entity_decode(strip_tags($line), ENT_QUOTES));
                }
            }
        }

        return $causes;
    }
}
