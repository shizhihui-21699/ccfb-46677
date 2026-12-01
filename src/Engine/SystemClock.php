<?php

declare(strict_types=1);

namespace Volley\Engine;

final class SystemClock implements Clock
{
    public function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }
}
