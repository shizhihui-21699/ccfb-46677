<?php

declare(strict_types=1);

namespace Volley\Model;

enum TeamId: string
{
    case A = 'A';
    case B = 'B';

    public function opponent(): self
    {
        return $this === self::A ? self::B : self::A;
    }
}
