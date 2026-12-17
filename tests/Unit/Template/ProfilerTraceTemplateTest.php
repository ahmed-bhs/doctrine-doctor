<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Template;

use AhmedBhs\DoctrineDoctor\Issue\PerformanceIssue;
use AhmedBhs\DoctrineDoctor\Template\TraceExtension;
use AhmedBhs\DoctrineDoctor\Translation\TwigTranslationExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ProfilerTraceTemplateTest extends TestCase
{
    #[Test]
    public function it_shows_the_application_levels_before_the_full_trace(): void
    {
        $html = $this->render([
            ['file' => '/app/vendor/doctrine/orm/src/AbstractQuery.php', 'line' => 689, 'class' => \Doctrine\ORM\AbstractQuery::class, 'function' => 'execute'],
            ['file' => '/app/src/Repository/EventRepository.php', 'line' => 299, 'class' => \Doctrine\ORM\AbstractQuery::class, 'function' => 'getResult'],
            ['file' => '/app/src/Controller/EventController.php', 'line' => 116, 'class' => 'App\Repository\EventRepository', 'function' => 'findByDateRange'],
        ]);

        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));
        self::assertStringContainsString('EventRepository::findByDateRange() src/Repository/EventRepository.php:299 Called from src/Controller/EventController.php:116 Full trace (3 calls)', $text);
        self::assertStringContainsString('<details class="dd-trace-line" open>', $html);
        self::assertStringNotContainsString('<details class="dd-trace-all" open>', $html);
    }

    #[Test]
    public function it_opens_the_full_trace_when_no_line_is_application_code(): void
    {
        $html = $this->render([['file' => '/app/vendor/acme/src/Listener.php', 'line' => 3]]);

        self::assertStringContainsString('<details class="dd-trace-all" open>', $html);
    }

    /**
     * @param list<array<string, mixed>> $trace
     */
    private function render(array $trace): string
    {
        $twig = new Environment(new ChainLoader([
            new FilesystemLoader(\dirname(__DIR__, 3) . '/templates'),
            new ArrayLoader(['card' => "{% import 'profiler/doctrine_doctor.html.twig' as panel %}{{ panel.render_issue(issue, 1, 'performance') }}"]),
        ]), ['strict_variables' => true]);
        $twig->addExtension(new TwigTranslationExtension());
        $twig->addExtension(new TraceExtension());
        $twig->addFilter(new TwigFilter('file_relative', static fn (string $file): ?string => str_starts_with($file, '/app/') ? substr($file, 5) : null));
        $twig->addFilter(new TwigFilter('file_link', static fn (string $file, int $line): string => "/open?file={$file}&line={$line}"));
        $twig->addFilter(new TwigFilter('doctrine_format_sql', static fn (string $sql, bool $highlight = false): string => $sql));
        $twig->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (mixed $value): mixed => \is_array($value) ? '' : $value));
        $twig->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => ''));

        return $twig->render('card', ['issue' => new PerformanceIssue([
            'type' => 'unused_eager_load',
            'title' => 'Over-Eager Loading',
            'description' => 'Too much.',
            'severity' => 'critical',
            'queries' => [['sql' => 'SELECT 1']],
            'backtrace' => $trace,
        ])]);
    }
}
