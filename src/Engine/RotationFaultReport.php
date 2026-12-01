<?php

declare(strict_types=1);

namespace Volley\Engine;

use Volley\Model\TeamId;

/**
 * Outcome of applying Rule 7.7 (rotational fault) and Rule 15.9.2.3
 * (identical cancellation mechanics for illegal substitutions).
 *
 * The report tells the recording desk:
 * - when the fault began (event sequence number and rally index),
 * - how many of the faulty team's points were cancelled,
 * - the score and line-up that play must resume from,
 * - which personnel changes inside the cancelled window were undone
 *   (casebook 2.3: "revert to as close to their original line-up as possible").
 */
final readonly class RotationFaultReport
{
    /**
     * @param list<int>    $cancelledPointSeqs   point events of the faulty team that were cancelled
     * @param list<int>    $undoneEventSeqs      substitution / libero replacement events rolled back
     * @param array<string,int> $scoreAfter      ['A' => x, 'B' => y] after rectification
     * @param array<int,int>  $courtAfter        position (1..6) => jersey number of the faulty team after rectification
     */
    public function __construct(
        public TeamId $faultyTeam,
        public int $faultEventSeq,
        public int $faultRallyIndex,
        public int $pointsCancelled,
        public array $cancelledPointSeqs,
        public array $undoneEventSeqs,
        public TeamId $nextServingTeam,
        public array $scoreAfter,
        public array $courtAfter,
    ) {
    }
}
