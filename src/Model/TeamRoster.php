<?php

declare(strict_types=1);

namespace Volley\Model;

/**
 * Immutable team registration for one match (Rule 4.1, Rule 19.1).
 *
 * Jersey numbers are 1..20 per Rule 4.3.3. Up to two players may be
 * designated Liberos (Rule 19.1.1); only one may be on court at a time.
 */
final class TeamRoster
{
    /**
     * @param non-empty-list<int> $playerNumbers all registered jersey numbers (liberos included)
     * @param list<int>           $liberoNumbers 0, 1 or 2 registered liberos
     */
    public function __construct(
        public readonly TeamId $team,
        public readonly array $playerNumbers,
        public readonly array $liberoNumbers = [],
    ) {
        if (count($playerNumbers) < 6) {
            throw new \InvalidArgumentException("Team {$team->value} must register at least 6 players");
        }
        if (count(array_unique($playerNumbers)) !== count($playerNumbers)) {
            throw new \InvalidArgumentException("Team {$team->value} has duplicate jersey numbers");
        }
        foreach ($playerNumbers as $n) {
            if ($n < 1 || $n > 20) {
                throw new \InvalidArgumentException("Jersey number $n outside the 1..20 range (Rule 4.3.3)");
            }
        }
        if (count($liberoNumbers) > 2) {
            throw new \InvalidArgumentException('At most two Liberos may be designated (Rule 19.1.1)');
        }
        foreach ($liberoNumbers as $n) {
            if (!in_array($n, $playerNumbers, true)) {
                throw new \InvalidArgumentException("Libero #$n is not on the team roster");
            }
        }
    }

    public function isRegistered(int $number): bool
    {
        return in_array($number, $this->playerNumbers, true);
    }

    public function isLibero(int $number): bool
    {
        return in_array($number, $this->liberoNumbers, true);
    }
}
