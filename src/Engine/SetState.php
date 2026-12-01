<?php

declare(strict_types=1);

namespace Volley\Engine;

use Volley\Model\TeamId;

/**
 * Mutable state of one set.
 */
final class SetState
{
    /** @var array<value-of<TeamId>, int> */
    public array $score = ['A' => 0, 'B' => 0];

    /** Team that is to make (or has just made) the current service. */
    public ?TeamId $servingTeam = null;

    /**
     * False between the service hit and the end of the rally.
     * Substitutions and Libero replacements are only legal while the ball is
     * out of play (Rules 15.11.1.1, 19.3.2.4).
     */
    public bool $ballOutOfPlay = true;

    /** Jersey number of the player who performed the most recent service hit. */
    public ?int $lastServer = null;

    /** Team of the most recent service hit. */
    public ?TeamId $lastServingTeam = null;

    public bool $ended = false;

    /**
     * Every recorded service hit in this set, in order:
     * [seq, team, player, rallyIndex] — used to locate the first fault.
     *
     * @var list<array{seq: int, team: value-of<TeamId>, player: int, rally: int}>
     */
    public array $serviceHits = [];

    /** Monotonic counter of completed rallies in this set. */
    public int $ralliesCompleted = 0;

    /**
     * Sanction events already applied, so a fault discovered late is not
     * sanctioned twice for the same service hit.
     *
     * @var list<int>
     */
    public array $sanctionedFaultSeqs = [];

    public function __construct(
        public readonly int $setIndex,
        public readonly int $targetPoints,
    ) {
    }

    public function isSetPointReached(): bool
    {
        $scores = array_values($this->score);
        $leader = max($scores);
        $trailer = min($scores);
        return $leader >= $this->targetPoints && ($leader - $trailer) >= 2;
    }

    public function snapshot(): self
    {
        $copy = new self($this->setIndex, $this->targetPoints);
        $copy->score = $this->score;
        $copy->servingTeam = $this->servingTeam;
        $copy->ballOutOfPlay = $this->ballOutOfPlay;
        $copy->lastServer = $this->lastServer;
        $copy->lastServingTeam = $this->lastServingTeam;
        $copy->ended = $this->ended;
        $copy->serviceHits = $this->serviceHits;
        $copy->ralliesCompleted = $this->ralliesCompleted;
        $copy->sanctionedFaultSeqs = $this->sanctionedFaultSeqs;
        return $copy;
    }
}
