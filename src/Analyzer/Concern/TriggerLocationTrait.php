<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Analyzer\Concern;

/**
 * Names the application code that triggered a query: "Event::getType() in Event.php:42".
 */
trait TriggerLocationTrait
{
    /**
     * @param array<int, array<string, mixed>>|null $backtrace
     */
    private function extractTriggerLocation(?array $backtrace): ?string
    {
        if (null === $backtrace || [] === $backtrace) {
            return null;
        }

        $frames = array_values($backtrace);
        $appFrameIndex = $this->findFirstApplicationFrameIndex($frames);

        if (null === $appFrameIndex) {
            return null;
        }

        $location = $this->formatFileLocation($frames[$appFrameIndex]);
        $caller = $this->extractCallerFromNextFrame($frames, $appFrameIndex);

        if (null !== $caller) {
            return $caller . ' in ' . $location;
        }

        return $location;
    }

    /**
     * @param array<int, array<string, mixed>> $frames
     */
    private function findFirstApplicationFrameIndex(array $frames): ?int
    {
        foreach ($frames as $index => $frame) {
            $file = $frame['file'] ?? null;
            if (\is_string($file) && !str_contains($file, '/vendor/')) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function formatFileLocation(array $frame): string
    {
        $file = $frame['file'] ?? '';
        $shortFile = basename(\is_string($file) ? $file : '');
        $line = $frame['line'] ?? null;

        return \is_int($line) ? $shortFile . ':' . $line : $shortFile;
    }

    /**
     * @param array<int, array<string, mixed>> $frames
     */
    private function extractCallerFromNextFrame(array $frames, int $appFrameIndex): ?string
    {
        if (!isset($frames[$appFrameIndex + 1])) {
            return null;
        }

        $callerFrame = $frames[$appFrameIndex + 1];
        $class = $callerFrame['class'] ?? null;
        $function = $callerFrame['function'] ?? null;

        if (\is_string($function) && str_contains($function, '{closure}')) {
            $function = '{closure}';
        }

        if (\is_string($class) && \is_string($function)) {
            return substr((string) strrchr('\\' . $class, '\\'), 1) . '::' . $function . '()';
        }

        return \is_string($function) ? $function . '()' : null;
    }
}
