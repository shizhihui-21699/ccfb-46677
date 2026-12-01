<?php

declare(strict_types=1);

namespace Volley\Engine;

use Volley\Model\LineUp;
use Volley\Model\Position;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;

/**
 * Mutable per-team state for one set.
 *
 * Court state is kept as a 6-element array indexed by Position value (1..6):
 * the jersey number currently occupying that position, or the acting Libero
 * when a back-row position has been replaced.
 */
final class TeamSetState
{
    /** @var array<int, int> position (1..6) => jersey number currently there */
    public array $court = [];

    /** Number of regular substitutions already charged in this set (Rule 15.1). */
    public int $substitutionsUsed = 0;

    /**
     * Regular-substitution bookkeeping (Rules 15.6.1/15.6.2).
     *
     * Each substitution is an outgoing => incoming pair. A starting player may
     * leave once and only return for the same substitute; a substitute may
     * enter once and only be replaced by the same starter. The history lets
     * the engine reconstruct the only legal "swap back" at any moment.
     *
     * @var list<array{out: int, in: int, position: int}>
     */
    public array $substitutionHistory = [];

    /** Jersey numbers that have already performed a regular substitution in this set. */
    public array $usedInSubstitution = [];

    // ----- Libero state (Rule 19.3) -----

    /** Acting Libero jersey number, or null when no Libero is on court. */
    public ?int $actingLibero = null;

    /** Position currently occupied by the acting Libero (always a back-row position). */
    public ?Position $liberoPosition = null;

    /**
     * The player the acting Libero replaced in this replacement spell.
     * Rule 19.3.2.2: the acting Libero can only be replaced by this player
     * (the "regular replacement player" for that position) or by the second Libero.
     */
    public ?int $liberoRegularReplacement = null;

    /**
     * A completed rally must separate two Libero replacements (Rule 19.3.2.1).
     * True after every Libero replacement; reset to false by the next point.
     */
    public bool $liberoReplacementPendingRally = false;

    /**
     * True when the acting Libero has been rotated into a front-row position
     * by a side-out: the next replacement is forced (Rule 19.3.2.1 exception)
     * and is exempt from the completed-rally gap.
     */
    public bool $liberoMustExitFrontRow = false;

    public ?LineUp $lineUp = null;

    /**
     * Players removed through an exceptional substitution (Rule 15.7):
     * they are not allowed to re-enter the match.
     *
     * @var list<int>
     */
    public array $exceptionalRemoved = [];

    public function __construct(
        public readonly TeamId $team,
        public readonly TeamRoster $roster,
    ) {
    }

    public function playerAt(Position $position): int
    {
        return $this->court[$position->value];
    }

    public function positionOf(int $player): ?Position
    {
        foreach ($this->court as $pos => $number) {
            if ($number === $player) {
                return Position::from($pos);
            }
        }
        return null;
    }

    public function isOnCourt(int $player): bool
    {
        return in_array($player, $this->court, true);
    }

    /**
     * Rotate every player one position clockwise (Rule 7.6.2).
     *
     * Each player moves from position p to rot(p) (2->1, 1->6, 6->5, ...),
     * so the new occupant of position q is the old occupant of rot^{-1}(q).
     */
    public function rotate(): void
    {
        $next = [];
        foreach (Position::cases() as $position) {
            $next[$position->afterClockwiseRotation()->value] = $this->court[$position->value];
        }
        $this->court = $next;

        if ($this->actingLibero !== null && $this->liberoPosition !== null) {
            $newPosition = $this->liberoPosition->afterClockwiseRotation();
            $this->liberoPosition = $newPosition;
            if ($newPosition->isFrontRow()) {
                // A Libero cannot play a front-row position: a replacement out
                // is now forced before the next service hit.
                $this->liberoMustExitFrontRow = true;
            }
        }
    }

    public function snapshot(): self
    {
        $copy = new self($this->team, $this->roster);
        $copy->court = $this->court;
        $copy->substitutionsUsed = $this->substitutionsUsed;
        $copy->substitutionHistory = $this->substitutionHistory;
        $copy->usedInSubstitution = $this->usedInSubstitution;
        $copy->actingLibero = $this->actingLibero;
        $copy->liberoPosition = $this->liberoPosition;
        $copy->liberoRegularReplacement = $this->liberoRegularReplacement;
        $copy->liberoReplacementPendingRally = $this->liberoReplacementPendingRally;
        $copy->liberoMustExitFrontRow = $this->liberoMustExitFrontRow;
        $copy->lineUp = $this->lineUp;
        $copy->exceptionalRemoved = $this->exceptionalRemoved;
        return $copy;
    }
}
