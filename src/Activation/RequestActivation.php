<?php

/*
 * This file is part of the Doctrine Doctor.
 * (c) 2025-2026 Ahmed EBEN HASSINE
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace AhmedBhs\DoctrineDoctor\Activation;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether Doctrine Doctor runs for the current request. With no activation cookie configured it always runs;
 * with one, only requests that carry the cookie (set by the browser extension) are recorded and analyzed.
 */
final class RequestActivation implements ResetInterface
{
    private bool $active;

    public function __construct(
        private readonly ?string $cookie = null,
    ) {
        $this->active = $this->isAlwaysOn();
    }

    public function update(Request $request): void
    {
        $value = $this->isAlwaysOn() ? null : $request->cookies->get((string) $this->cookie);
        $this->active = $this->isAlwaysOn() || (null !== $value && '' !== $value && '0' !== $value);
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function cookieName(): ?string
    {
        return $this->cookie;
    }

    public function reset(): void
    {
        $this->active = $this->isAlwaysOn();
    }

    private function isAlwaysOn(): bool
    {
        return null === $this->cookie || '' === $this->cookie;
    }
}
