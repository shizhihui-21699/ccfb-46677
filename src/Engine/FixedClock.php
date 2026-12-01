<?php

declare(strict_types=1);

namespace Volley\Engine;

/**
 * Deterministic clock for tests: timestamps advance by a fixed step each call.
 */
final class FixedClock implements Clock
{
    private int $tick = 0;

    public function __construct(
        private readonly string $base = '2026-01-01T10:00:00+00:00',
        private readonly int $stepSeconds = 1,
    ) {
    }

    public function now(): string
    {
        $dt = new \DateTimeImmutable($this->base);
        return $dt->modify('+' . ($this->tick++ * $this->stepSeconds) . ' seconds')
            ->format(\DateTimeInterface::ATOM);
    }
}
