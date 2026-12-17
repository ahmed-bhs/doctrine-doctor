<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\AiMate;

use AhmedBhs\DoctrineDoctor\AiMate\Capability\DoctrineDoctorIssuesTool;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Discovery\ReflectionDiscoverer;

/**
 * The tool must be found by Mate's own discovery, as `mate discover` scans the
 * extension's scan-dirs (extra.ai-mate in composer.json).
 */
final class DoctrineDoctorIssuesToolDiscoveryTest extends TestCase
{
    #[Test]
    public function mate_discovers_the_doctrine_doctor_issues_tool(): void
    {
        if (!class_exists(ReflectionDiscoverer::class)) {
            self::markTestSkipped('symfony/ai-mate is not installed');
        }

        $capabilities = new ReflectionDiscoverer()->discover(\dirname(__DIR__, 2), ['src/AiMate/Capability']);

        $tools = [];
        foreach ($capabilities->getTools() as $tool) {
            $tools[$tool->name] = $tool;
        }

        self::assertArrayHasKey('doctrine-doctor-issues', $tools);
        self::assertSame(DoctrineDoctorIssuesTool::class, $tools['doctrine-doctor-issues']->handlerClass);
        self::assertSame('getIssues', $tools['doctrine-doctor-issues']->handlerMethod);
    }
}
