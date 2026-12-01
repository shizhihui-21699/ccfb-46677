<?php

declare(strict_types=1);

namespace Volley\Model;

/**
 * Court positions per Rule 7.4.1.
 *
 * 4 (front-left), 3 (front-centre), 2 (front-right)
 * 5 (back-left),  6 (back-centre),  1 (back-right)
 *
 * On rotation (Rule 7.6.2) every player moves one position clockwise:
 * 2 -> 1 (server), 1 -> 6, 6 -> 5, 5 -> 4, 4 -> 3, 3 -> 2.
 */
enum Position: int
{
    case P1 = 1;
    case P2 = 2;
    case P3 = 3;
    case P4 = 4;
    case P5 = 5;
    case P6 = 6;

    public function isBackRow(): bool
    {
        return in_array($this, [self::P1, self::P5, self::P6], true);
    }

    public function isFrontRow(): bool
    {
        return !$this->isBackRow();
    }

    /**
     * Position occupied after one clockwise rotation.
     */
    public function afterClockwiseRotation(): self
    {
        return match ($this) {
            self::P2 => self::P1,
            self::P1 => self::P6,
            self::P6 => self::P5,
            self::P5 => self::P4,
            self::P4 => self::P3,
            self::P3 => self::P2,
        };
    }
}
