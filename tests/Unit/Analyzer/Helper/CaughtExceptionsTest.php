<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Analyzer\Helper;

use AhmedBhs\DoctrineDoctor\Analyzer\Helper\CaughtExceptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CaughtExceptions::class)]
final class CaughtExceptionsTest extends TestCase
{
    private const int CAP = 50;

    protected function setUp(): void
    {
        CaughtExceptions::flush();
    }

    #[Test]
    public function it_tells_where_an_exception_was_caught_and_counts_repeats(): void
    {
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                throw new \RuntimeException('no metadata');
            } catch (\RuntimeException $e) {
                CaughtExceptions::record($e);
            }
        }

        $entries = CaughtExceptions::flush();

        self::assertCount(1, $entries);
        self::assertSame(sprintf('CaughtExceptionsTest.php:%d', __LINE__ - 7), $entries[0]['caught_at']);
        self::assertSame(\RuntimeException::class, $entries[0]['exception']);
        self::assertSame('no metadata', $entries[0]['message']);
        self::assertSame(2, $entries[0]['count']);
        self::assertSame([], CaughtExceptions::flush(), 'flush() forgets what it returned');
    }

    #[Test]
    public function it_keeps_a_bounded_number_of_distinct_exceptions(): void
    {
        foreach (range(1, self::CAP + 10) as $index) {
            CaughtExceptions::record(new \LogicException(sprintf('failure %d', $index)));
        }

        self::assertCount(self::CAP, CaughtExceptions::flush());
    }
}
