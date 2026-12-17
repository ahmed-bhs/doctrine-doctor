<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Collector;

use AhmedBhs\DoctrineDoctor\Collector\Helper\QueryEnricher;
use AhmedBhs\DoctrineDoctor\Collector\RowCount\RowCountStatement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QueryEnricherTest extends TestCase
{
    #[Test]
    public function it_removes_the_frames_of_the_bundle_itself(): void
    {
        $application = ['file' => '/app/src/Repository/EventRepository.php', 'line' => 299];
        $own = ['file' => new \ReflectionClass(RowCountStatement::class)->getFileName(), 'line' => 39];

        $queries = new QueryEnricher(null)->enrich('default', [['sql' => 'SELECT 1', 'backtrace' => [$own, $application]], ['sql' => 'SELECT 2']]);

        self::assertSame([['sql' => 'SELECT 1', 'backtrace' => [$application]], ['sql' => 'SELECT 2']], $queries);
    }
}
