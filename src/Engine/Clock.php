<?php

declare(strict_types=1);

namespace Volley\Engine;

interface Clock
{
    public function now(): string;
}
