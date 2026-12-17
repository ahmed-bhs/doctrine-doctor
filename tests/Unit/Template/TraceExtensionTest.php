<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Tests\Unit\Template;

use AhmedBhs\DoctrineDoctor\Template\TraceExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TraceExtensionTest extends TestCase
{
    #[Test]
    public function it_names_the_method_that_contains_each_line_and_marks_application_code(): void
    {
        $frames = TraceExtension::frames([
            ['file' => '/app/vendor/doctrine/orm/src/AbstractQuery.php', 'line' => 689, 'class' => \Doctrine\ORM\AbstractQuery::class, 'function' => 'execute'],
            ['file' => '/app/src/Repository/EventRepository.php', 'line' => 299, 'class' => \Doctrine\ORM\AbstractQuery::class, 'function' => 'getResult'],
            ['class' => 'App\Repository\EventRepository', 'function' => 'findByDateRange'],
            ['file' => '/app/public/index.php', 'line' => 25, 'class' => \Symfony\Component\HttpKernel\Kernel::class, 'function' => 'handle'],
        ]);

        self::assertSame([false, true, false], array_column($frames, 'app'));
        self::assertSame(['AbstractQuery::getResult()', 'EventRepository::findByDateRange()', null], array_column($frames, 'method'));
    }

    #[Test]
    public function it_keeps_the_class_or_field_an_analyzer_points_to(): void
    {
        self::assertSame('TypeEvent', TraceExtension::frames([['file' => '/app/src/Entity/TypeEvent.php', 'line' => 10, 'class' => 'App\Entity\TypeEvent']])[0]['method']);
        self::assertSame('User::$orders', TraceExtension::frames([['file' => '/app/src/Entity/User.php', 'line' => 10, 'class' => 'App\Entity\User', 'function' => '$orders']])[0]['method']);
        self::assertSame([], TraceExtension::frames(null));
    }

    #[Test]
    public function it_points_to_the_twig_template_instead_of_its_compiled_file(): void
    {
        $compiled = sys_get_temp_dir() . '/dd_twig_' . uniqid() . '.php';
        file_put_contents($compiled, <<<'PHP'
            <?php
            // line 3
            yield "a";
            // line 12
            yield $order->getCustomer();
            return new Source("", "order/index.html.twig", "/app/templates/order/index.html.twig");
            PHP);

        try {
            $frames = TraceExtension::frames([
                ['file' => $compiled, 'line' => 5, 'class' => 'App\Entity\Order', 'function' => 'getCustomer'],
                ['file' => $compiled, 'line' => 5, 'class' => '__TwigTemplate_1', 'function' => 'block_body'],
                ['file' => '/app/src/Controller/OrderController.php', 'line' => 40, 'function' => 'render'],
            ]);
        } finally {
            unlink($compiled);
        }

        self::assertCount(2, $frames);
        self::assertSame(['file' => '/app/templates/order/index.html.twig', 'line' => 12, 'method' => null, 'call' => 'getCustomer', 'app' => true], $frames[0]);
    }

    #[Test]
    public function it_points_to_a_large_twig_template(): void
    {
        // The template source is copied into the compiled file: a long one must not exhaust the regex engine.
        $source = str_repeat("{% for order in orders %}<td>{{ order.customer.name }}</td>\\n{% endfor %}\\n", 2000);
        $compiled = sys_get_temp_dir() . '/dd_twig_' . uniqid() . '.php';
        file_put_contents($compiled, "<?php\n// line 7\nyield \$order->getCustomer();\nreturn new Source(\"" . $source . "\", \"order/index.html.twig\", \"/app/templates/order/index.html.twig\");\n");

        try {
            $frames = TraceExtension::frames([
                ['file' => $compiled, 'line' => 3, 'class' => 'App\Entity\Order', 'function' => 'getCustomer'],
                ['file' => '/app/src/Controller/OrderController.php', 'line' => 40, 'function' => 'render'],
            ]);
        } finally {
            unlink($compiled);
        }

        self::assertSame('/app/templates/order/index.html.twig', $frames[0]['file']);
        self::assertSame(7, $frames[0]['line']);
    }
}
