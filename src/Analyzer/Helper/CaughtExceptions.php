<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Helper;

/**
 * Exceptions an analyzer caught and went on from. Without it, an analyzer that breaks only
 * reports less, and nobody can tell. The profiler shows them in debug mode.
 */
final class CaughtExceptions
{
    private const int MAX_ENTRIES = 50;

    /** @var array<string, array{caught_at: string, exception: string, message: string, thrown_at: string, count: int}> */
    private static array $entries = [];

    public static function record(\Throwable $exception): void
    {
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
        $caughtAt = basename($caller['file'] ?? '?') . ':' . ($caller['line'] ?? 0);
        $key = $caughtAt . ' ' . $exception::class . ' ' . $exception->getMessage();

        if (isset(self::$entries[$key])) {
            ++self::$entries[$key]['count'];

            return;
        }

        if (count(self::$entries) >= self::MAX_ENTRIES) {
            return;
        }

        self::$entries[$key] = [
            'caught_at' => $caughtAt,
            'exception' => $exception::class,
            'message'   => mb_substr($exception->getMessage(), 0, 300),
            'thrown_at' => basename($exception->getFile()) . ':' . $exception->getLine(),
            'count'     => 1,
        ];
    }

    /**
     * The exceptions recorded since the last call, then forgets them.
     *
     * @return list<array{caught_at: string, exception: string, message: string, thrown_at: string, count: int}>
     */
    public static function flush(): array
    {
        $entries = array_values(self::$entries);
        self::$entries = [];

        return $entries;
    }
}
