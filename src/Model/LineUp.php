<?php

declare(strict_types=1);

namespace Volley\Model;

use Volley\Rules\RulesViolation;

/**
 * Starting line-up of one set (Rule 7.3.2).
 *
 * The six entries are the players occupying positions 1..6 at the start of
 * the set and define the rotational order that must be maintained (Rule 7.3.1).
 * Liberos cannot be part of a starting line-up: they enter through a Libero
 * replacement only after the 2nd referee has checked the line-up (Rule 19.3.2.3).
 */
final class LineUp
{
    /** @var array<int, int> position number (1..6) => jersey number */
    private array $playersByPosition;

    /**
     * @param array<int, int> $playersByPosition position number (1..6) => jersey number
     */
    public function __construct(array $playersByPosition, TeamRoster $roster)
    {
        ksort($playersByPosition);
        if (array_keys($playersByPosition) !== [1, 2, 3, 4, 5, 6]) {
            throw new RulesViolation(
                RulesViolation::CODE_LINEUP_INVALID,
                'A line-up must contain exactly positions 1 through 6',
                '7.3.1',
            );
        }
        $numbers = array_values($playersByPosition);
        if (count(array_unique($numbers)) !== 6) {
            throw new RulesViolation(
                RulesViolation::CODE_LINEUP_INVALID,
                'A line-up must contain six different players',
                '7.3.1',
            );
        }
        foreach ($numbers as $number) {
            if (!$roster->isRegistered($number)) {
                throw new RulesViolation(
                    RulesViolation::CODE_PLAYER_NOT_REGISTERED,
                    "Player #$number is not registered on the team roster",
                    '4.1.3',
                    ['player' => $number],
                );
            }
            if ($roster->isLibero($number)) {
                throw new RulesViolation(
                    RulesViolation::CODE_LINEUP_INVALID,
                    "Libero #$number cannot be listed on the starting line-up (Rule 19.3.2.3)",
                    '19.3.2.3',
                    ['player' => $number],
                );
            }
        }
        $this->playersByPosition = $playersByPosition;
    }

    public function playerAt(Position $position): int
    {
        return $this->playersByPosition[$position->value];
    }

    /**
     * @return array<int, int> position number (1..6) => jersey number
     */
    public function all(): array
    {
        return $this->playersByPosition;
    }
}
