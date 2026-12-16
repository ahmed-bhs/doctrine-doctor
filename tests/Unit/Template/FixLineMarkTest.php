<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Template;

use AhmedBhs\DoctrineDoctor\Template\Renderer\PhpTemplateRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A template marks the line that does the fix with a trailing //!: the profiler circles it.
 * The mark never reaches the reader as text, so the CLI and a copied example stay clean.
 */
final class FixLineMarkTest extends TestCase
{
    #[Test]
    public function it_turns_the_mark_into_an_empty_tag_the_cli_strips(): void
    {
        $renderer = new PhpTemplateRenderer(\dirname(__DIR__, 3) . '/src/Template/Suggestions', new NullLogger());
        $code = $renderer->render('Performance/deep_offset_pagination', ['offset' => 50000])['code'];

        self::assertStringNotContainsString('//!', $code);
        self::assertStringContainsString("-&gt;where('u.id &gt; :lastId')<i data-dd-fix></i>", $code);
        self::assertStringNotContainsString('//!', strip_tags($code));
    }
}
