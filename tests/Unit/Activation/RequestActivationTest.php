<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Activation;

use AhmedBhs\DoctrineDoctor\Activation\RequestActivation;
use AhmedBhs\DoctrineDoctor\Collector\RowCount\RowCountRecorder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestActivationTest extends TestCase
{
    #[Test]
    public function it_is_always_on_without_a_cookie_name(): void
    {
        $activation = new RequestActivation(null);
        $activation->update(new Request());

        self::assertTrue($activation->isActive());
    }

    #[Test]
    public function it_runs_only_for_requests_with_the_cookie(): void
    {
        $activation = new RequestActivation('DOCTRINE_DOCTOR');
        self::assertFalse($activation->isActive(), 'Off before the request is known');

        $activation->update(new Request(cookies: ['DOCTRINE_DOCTOR' => '1']));
        self::assertTrue($activation->isActive());

        $activation->update(new Request(cookies: ['DOCTRINE_DOCTOR' => '0']));
        self::assertFalse($activation->isActive());

        $activation->update(new Request());
        self::assertFalse($activation->isActive());
    }

    #[Test]
    public function reset_turns_it_off_again_for_the_next_request(): void
    {
        $activation = new RequestActivation('DOCTRINE_DOCTOR');
        $activation->update(new Request(cookies: ['DOCTRINE_DOCTOR' => '1']));
        $activation->reset();

        self::assertFalse($activation->isActive());
    }

    #[Test]
    public function the_row_counter_records_nothing_when_off(): void
    {
        $activation = new RequestActivation('DOCTRINE_DOCTOR');
        $recorder = new RowCountRecorder($activation);

        self::assertNull($recorder->start('default', 'SELECT 1'));
        $recorder->entityHydrated('user');
        self::assertSame([], $recorder->hydratedByTable());

        $activation->update(new Request(cookies: ['DOCTRINE_DOCTOR' => '1']));
        self::assertNotNull($recorder->start('default', 'SELECT 1'));
    }
}
