<?php

declare(strict_types=1);

namespace Volley\Engine;

use Volley\Model\LineUp;
use Volley\Model\MatchEvent;
use Volley\Model\Position;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;
use Volley\Rules\RulesViolation;

/**
 * The rules engine. One instance owns one match and its append-only event log.
 *
 * Every public mutator validates the request against the FIVB 2025-2028
 * rules, mutates the in-memory state and appends a MatchEvent. State can be
 * rebuilt at any time by replaying the log, which is also the mechanism used
 * to locate the exact moment of a rotational fault (Rule 7.7.2).
 */
final class MatchEngine
{
    public const MAX_REGULAR_SUBSTITUTIONS = 6; // Rule 15.1

    /** @var array<value-of<TeamId>, TeamRoster> */
    private array $rosters;

    /** @var array<int, SetState> */
    private array $sets = [];

    /** @var array<int, array<value-of<TeamId>, TeamSetState>> */
    private array $teamStates = [];

    /** @var list<MatchEvent> */
    private array $events = [];

    private ?int $currentSet = null;
    private bool $matchEnded = false;
    private int $seq = 0;

    /**
     * Pending line-ups for the next set, keyed by team value.
     *
     * @var array<value-of<TeamId>, LineUp>
     */
    private array $pendingLineUps = [];

    /**
     * Full-state snapshots taken at safe boundaries (set start, after a
     * sanctioned rotation fault). Used to roll state back when a fault that
     * started several rallies ago is discovered late.
     *
     * @var list<array{afterSeq: int, set: SetState, teams: array<value-of<TeamId>, TeamSetState>}>
     */
    private array $snapshots = [];

    public function __construct(
        TeamRoster $rosterA,
        TeamRoster $rosterB,
        private readonly Clock $clock = new SystemClock(),
    ) {
        $this->rosters = ['A' => $rosterA, 'B' => $rosterB];
    }

    /**
     * Rebuild an engine from a persisted event log.
     *
     * @param list<MatchEvent> $events
     */
    public static function replay(TeamRoster $rosterA, TeamRoster $rosterB, array $events, Clock $clock = new SystemClock()): self
    {
        $engine = new self($rosterA, $rosterB, $clock);
        foreach ($events as $event) {
            $engine->applyHistoricalEvent($event);
        }
        return $engine;
    }

    // ------------------------------------------------------------------
    // Set management
    // ------------------------------------------------------------------

    /**
     * Record a team's starting line-up for the next set (Rule 7.3.2).
     *
     * @param array<int, int> $playersByPosition position (1..6) => jersey number
     */
    public function submitLineUp(TeamId $team, array $playersByPosition): MatchEvent
    {
        if ($this->currentSet !== null && !$this->sets[$this->currentSet]->ended) {
            throw new RulesViolation(
                RulesViolation::CODE_SET_NOT_ACTIVE,
                'Line-ups can only be submitted before a set starts',
                '7.3.2',
            );
        }
        $lineUp = new LineUp($playersByPosition, $this->rosters[$team->value]);
        $this->pendingLineUps[$team->value] = $lineUp;

        return $this->append(MatchEvent::TYPE_LINEUP, [
            'team' => $team->value,
            'players_by_position' => $lineUp->all(),
        ]);
    }

    /**
     * Start the next set. Both line-ups must have been submitted.
     */
    public function startSet(TeamId $firstServer): MatchEvent
    {
        if ($this->currentSet !== null && !$this->sets[$this->currentSet]->ended) {
            throw new RulesViolation(
                RulesViolation::CODE_SET_NOT_ACTIVE,
                'The previous set has not ended',
                '6.2',
            );
        }
        if ($this->matchEnded) {
            throw new RulesViolation(RulesViolation::CODE_SET_ENDED, 'The match is already over', '6.3');
        }
        foreach (TeamId::cases() as $team) {
            if (!isset($this->pendingLineUps[$team->value])) {
                throw new RulesViolation(
                    RulesViolation::CODE_LINEUP_NOT_SUBMITTED,
                    "Team {$team->value} has not submitted a line-up",
                    '7.3.2',
                );
            }
        }

        $setIndex = count($this->sets) + 1;
        $target = $setIndex === 5 ? 15 : 25; // Rules 6.2 / 6.3.2
        $set = new SetState($setIndex, $target);
        $set->servingTeam = $firstServer;

        $states = [];
        foreach (TeamId::cases() as $team) {
            $lineUp = $this->pendingLineUps[$team->value];
            $state = new TeamSetState($team, $this->rosters[$team->value]);
            $state->lineUp = $lineUp;
            foreach (Position::cases() as $position) {
                $state->court[$position->value] = $lineUp->playerAt($position);
            }
            $states[$team->value] = $state;
        }

        $this->sets[$setIndex] = $set;
        $this->teamStates[$setIndex] = $states;
        $this->currentSet = $setIndex;
        $this->pendingLineUps = [];

        $event = $this->append(MatchEvent::TYPE_SET_START, [
            'target_points' => $target,
            'first_server' => $firstServer->value,
        ]);
        $this->takeSnapshot($event->seq);
        return $event;
    }

    // ------------------------------------------------------------------
    // Service (Rules 7.7, 12.2)
    // ------------------------------------------------------------------

    /**
     * Record a service hit. Returns whether the server matches the
     * rotational order; the rally itself is always allowed to proceed so a
     * fault discovered after the rally follows Rule 7.7.1.1 (single point to
     * the opponent regardless of the rally result — see casebook 2.5).
     */
    public function recordServiceHit(TeamId $team, int $player): ServiceHitResult
    {
        [$set, $state] = $this->activeContext($team);

        if ($set->servingTeam !== $team) {
            throw new RulesViolation(
                RulesViolation::CODE_WRONG_SERVER,
                "Team {$team->value} is not the team entitled to serve",
                '12.2',
                ['team' => $team->value],
            );
        }
        if (!$set->ballOutOfPlay) {
            throw new RulesViolation(
                RulesViolation::CODE_RALLY_NOT_COMPLETED,
                'The previous rally is not completed',
                '6.1.3',
            );
        }
        $this->assertRegistered($team, $player);
        if ($this->rosters[$team->value]->isLibero($player)) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_CANNOT_SERVE,
                "Libero #$player is not allowed to serve",
                '19.3.1.3',
                ['player' => $player],
            );
        }
        if ($state->liberoMustExitFrontRow) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_BACK_ROW_ONLY,
                'The acting Libero has rotated into a front-row position; a Libero replacement is required before service',
                '19.3.1.1',
            );
        }

        $expected = $state->playerAt(Position::P1);
        $valid = $player === $expected;

        $event = $this->append(MatchEvent::TYPE_SERVICE_HIT, [
            'team' => $team->value,
            'player' => $player,
            'expected_server' => $expected,
            'valid' => $valid,
            'rally' => $set->ralliesCompleted + 1,
        ]);

        $set->ballOutOfPlay = false;
        $set->lastServer = $player;
        $set->lastServingTeam = $team;
        $set->serviceHits[] = [
            'seq' => $event->seq,
            'team' => $team->value,
            'player' => $player,
            'rally' => $set->ralliesCompleted + 1,
        ];

        return new ServiceHitResult(
            $team,
            $player,
            $expected,
            $valid,
            $event->seq,
            $valid ? null : RulesViolation::CODE_WRONG_SERVER,
        );
    }

    // ------------------------------------------------------------------
    // Points (Rule 6.1)
    // ------------------------------------------------------------------

    /**
     * Record the outcome of the current rally.
     */
    public function recordPoint(TeamId $winner): MatchEvent
    {
        [$set] = $this->activeContext($winner);
        if ($set->ballOutOfPlay) {
            throw new RulesViolation(
                RulesViolation::CODE_RALLY_NOT_COMPLETED,
                'A point can only be recorded after a service hit',
                '6.1.3',
            );
        }

        $rallyIndex = $set->ralliesCompleted + 1;
        $rotated = $this->awardPoint($winner);
        $event = $this->append(MatchEvent::TYPE_POINT, [
            'winner' => $winner->value,
            'rally' => $rallyIndex,
            'rotated' => $rotated,
            'score_after' => $set->score,
        ]);
        $this->checkSetEnd($event->seq);
        return $event;
    }

    // ------------------------------------------------------------------
    // Regular substitutions (Rule 15)
    // ------------------------------------------------------------------

    /**
     * Record one regular substitution (outgoing leaves, incoming enters).
     */
    public function substitute(TeamId $team, int $outgoing, int $incoming, bool $exceptional = false): MatchEvent
    {
        $events = $this->substituteMany($team, [[$outgoing, $incoming]], $exceptional);
        return $events[0];
    }

    /**
     * Record several pairs in one request (Rule 15.2.2: multiple players may
     * be substituted at the same time). All pairs are validated before any
     * change is applied, so a rejected pair never leaves partial state.
     *
     * @param list<array{0:int, 1:int}> $pairs
     * @return list<MatchEvent>
     */
    public function substituteMany(TeamId $team, array $pairs, bool $exceptional = false): array
    {
        [$set, $state] = $this->activeContext($team);
        if (!$set->ballOutOfPlay) {
            throw new RulesViolation(
                RulesViolation::CODE_SUB_DURING_RALLY,
                'Substitutions are only allowed while the ball is out of play',
                '15.11.1.1',
            );
        }
        if ($pairs === []) {
            throw new \InvalidArgumentException('At least one substitution pair is required');
        }

        // Phase 1: full validation on a planning copy, no state mutation yet.
        $plannedCourt = $state->court;
        $plannedCount = $state->substitutionsUsed;
        $partnerMap = $this->substitutionPartnerMap($state);
        $appearances = $this->substitutionAppearances($state);

        foreach ($pairs as [$outgoing, $incoming]) {
            $this->assertRegistered($team, $outgoing);
            $this->assertRegistered($team, $incoming);
            if ($this->rosters[$team->value]->isLibero($outgoing) || $this->rosters[$team->value]->isLibero($incoming)) {
                throw new RulesViolation(
                    RulesViolation::CODE_LIBERO_NOT_VIA_SUBSTITUTION,
                    'Liberos can only enter or leave through Libero replacements (Rule 19.3.2.1), never regular substitutions',
                    '19.3.2.1',
                );
            }
            if (!in_array($outgoing, $plannedCourt, true)) {
                throw new RulesViolation(
                    RulesViolation::CODE_PAIR_MISMATCH,
                    "Player #$outgoing is not on court and cannot be substituted out",
                    '15.5.1',
                    ['player' => $outgoing],
                );
            }
            if (in_array($incoming, $plannedCourt, true)) {
                throw new RulesViolation(
                    RulesViolation::CODE_PAIR_MISMATCH,
                    "Player #$incoming is already on court",
                    '15.5.1',
                    ['player' => $incoming],
                );
            }

            if ($exceptional) {
                // Rule 15.7: any non-Libero off-court player may replace an
                // injured/expelled player; regular limits do not apply.
                continue;
            }

            if ($plannedCount >= self::MAX_REGULAR_SUBSTITUTIONS) {
                throw new RulesViolation(
                    RulesViolation::CODE_SUBSTITUTION_LIMIT,
                    'The six regular substitutions for this set are already used (Rule 15.1)',
                    '15.1',
                    ['used' => $plannedCount, 'limit' => self::MAX_REGULAR_SUBSTITUTIONS],
                );
            }

            // Rules 15.6.1/15.6.2: leave once / re-enter once, same partner only.
            if (isset($partnerMap[$outgoing]) && $partnerMap[$outgoing] !== $incoming) {
                throw new RulesViolation(
                    RulesViolation::CODE_PAIR_MISMATCH,
                    "Player #$outgoing can only be swapped with #{$partnerMap[$outgoing]}",
                    '15.6',
                    ['player' => $outgoing, 'required_partner' => $partnerMap[$outgoing]],
                );
            }
            if (isset($partnerMap[$incoming]) && $partnerMap[$incoming] !== $outgoing) {
                throw new RulesViolation(
                    RulesViolation::CODE_PAIR_MISMATCH,
                    "Player #$incoming can only be swapped with #{$partnerMap[$incoming]}",
                    '15.6',
                    ['player' => $incoming, 'required_partner' => $partnerMap[$incoming]],
                );
            }
            if (($appearances[$outgoing] ?? 0) >= 2 || ($appearances[$incoming] ?? 0) >= 2) {
                throw new RulesViolation(
                    RulesViolation::CODE_PLAYER_ALREADY_USED,
                    'A player may only leave once and re-enter once per set (Rule 15.6)',
                    '15.6',
                );
            }

            $position = $this->positionInCourt($plannedCourt, $outgoing);
            $plannedCourt[$position] = $incoming;
            $plannedCount++;
            $appearances[$outgoing] = ($appearances[$outgoing] ?? 0) + 1;
            $appearances[$incoming] = ($appearances[$incoming] ?? 0) + 1;
            $partnerMap[$outgoing] = $incoming;
            $partnerMap[$incoming] = $outgoing;
        }

        // Phase 2: apply and record one event per pair.
        $events = [];
        foreach ($pairs as [$outgoing, $incoming]) {
            $position = $state->positionOf($outgoing);
            assert($position instanceof Position);
            $state->court[$position->value] = $incoming;
            $state->substitutionHistory[] = [
                'out' => $outgoing,
                'in' => $incoming,
                'position' => $position->value,
                'exceptional' => $exceptional,
            ];
            $state->usedInSubstitution[] = $outgoing;
            $state->usedInSubstitution[] = $incoming;
            if (!$exceptional) {
                $state->substitutionsUsed++;
            } else {
                // Rule 15.7: the removed player may not re-enter the match.
                $state->exceptionalRemoved[] = $outgoing;
            }

            $events[] = $this->append(MatchEvent::TYPE_SUBSTITUTION, [
                'team' => $team->value,
                'outgoing' => $outgoing,
                'incoming' => $incoming,
                'position' => $position->value,
                'exceptional' => $exceptional,
                'substitutions_used' => $state->substitutionsUsed,
            ]);
        }
        return $events;
    }

    // ------------------------------------------------------------------
    // Libero replacements (Rule 19.3)
    // ------------------------------------------------------------------

    /**
     * Record a Libero replacement: either a Libero entering for a back-row
     * player, or the acting Libero leaving (replaced by the regular
     * replacement player or the second Libero).
     */
    public function liberoReplace(TeamId $team, int $entering, int $leaving): MatchEvent
    {
        [$set, $state] = $this->activeContext($team);
        $roster = $this->rosters[$team->value];

        if ($roster->liberoNumbers === []) {
            throw new RulesViolation(
                RulesViolation::CODE_NO_LIBERO,
                "Team {$team->value} has no registered Libero",
                '19.1.1',
            );
        }
        if (!$set->ballOutOfPlay) {
            throw new RulesViolation(
                RulesViolation::CODE_SUB_DURING_RALLY,
                'Libero replacements are only allowed while the ball is out of play',
                '19.3.2.4',
            );
        }
        $this->assertRegistered($team, $entering);
        $this->assertRegistered($team, $leaving);

        if ($state->actingLibero !== null) {
            // ---- Acting Libero leaves the court (or switches with 2nd Libero) ----
            if ($leaving !== $state->actingLibero) {
                throw new RulesViolation(
                    RulesViolation::CODE_LIBERO_ILLEGAL_PAIR,
                    "Only the acting Libero #{$state->actingLibero} can leave right now",
                    '19.3.2.2',
                );
            }
            $allowedRegular = $state->liberoRegularReplacement;
            $isSecondLibero = $roster->isLibero($entering) && $entering !== $state->actingLibero;
            if ($entering !== $allowedRegular && !$isSecondLibero) {
                throw new RulesViolation(
                    RulesViolation::CODE_LIBERO_ILLEGAL_PAIR,
                    "The acting Libero can only be replaced by #$allowedRegular (the regular replacement player) or the second Libero",
                    '19.3.2.2',
                    ['required_player' => $allowedRegular],
                );
            }
            if ($state->liberoReplacementPendingRally && !$state->liberoMustExitFrontRow) {
                throw new RulesViolation(
                    RulesViolation::CODE_LIBERO_REPLACEMENT_RALLY,
                    'A completed rally must separate two Libero replacements (Rule 19.3.2.1)',
                    '19.3.2.1',
                );
            }

            $position = $state->liberoPosition;
            assert($position instanceof Position);
            if ($isSecondLibero) {
                // Libero-to-Libero switch: the second Libero takes over the
                // same court position; the regular replacement player stays
                // off court and remains the only player allowed to swap back.
                $state->court[$position->value] = $entering;
                $state->actingLibero = $entering;
            } else {
                $state->court[$position->value] = $entering;
                $state->actingLibero = null;
                $state->liberoPosition = null;
                $state->liberoRegularReplacement = null;
            }
            $state->liberoMustExitFrontRow = false;
            $state->liberoReplacementPendingRally = true;

            return $this->append(MatchEvent::TYPE_LIBERO_REPLACEMENT, [
                'team' => $team->value,
                'entering' => $entering,
                'leaving' => $leaving,
                'position' => $position->value,
                'kind' => $isSecondLibero ? 'libero_switch' : 'libero_out',
            ]);
        }

        // ---- A Libero enters for a back-row player ----
        if (!$roster->isLibero($entering)) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_ILLEGAL_PAIR,
                "Player #$entering is not a registered Libero",
                '19.3.1.1',
            );
        }
        if ($roster->isLibero($leaving)) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_ILLEGAL_PAIR,
                'A Libero cannot replace another Libero directly while no Libero is acting',
                '19.3.2.2',
            );
        }
        $position = $state->positionOf($leaving);
        if ($position === null) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_ILLEGAL_PAIR,
                "Player #$leaving is not on court",
                '19.3.1.1',
            );
        }
        if ($position->isFrontRow()) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_BACK_ROW_ONLY,
                "The Libero may only replace a back-row player; position {$position->value} is a front-row position",
                '19.3.1.1',
                ['position' => $position->value],
            );
        }
        if ($state->liberoReplacementPendingRally) {
            throw new RulesViolation(
                RulesViolation::CODE_LIBERO_REPLACEMENT_RALLY,
                'A completed rally must separate two Libero replacements (Rule 19.3.2.1)',
                '19.3.2.1',
            );
        }

        $state->court[$position->value] = $entering;
        $state->actingLibero = $entering;
        $state->liberoPosition = $position;
        $state->liberoRegularReplacement = $leaving;
        $state->liberoReplacementPendingRally = true;
        $state->liberoMustExitFrontRow = false;

        return $this->append(MatchEvent::TYPE_LIBERO_REPLACEMENT, [
            'team' => $team->value,
            'entering' => $entering,
            'leaving' => $leaving,
            'position' => $position->value,
            'kind' => 'libero_in',
        ]);
    }

    // ------------------------------------------------------------------
    // Rotational fault — Rule 7.7
    // ------------------------------------------------------------------

    /**
     * Sanction a rotational (wrong server) fault.
     *
     * Works for both immediate detection (buzzer at the service hit) and late
     * discovery (several rallies later). The engine locates the earliest
     * unsanctioned faulty service hit, rolls all state back to the moment
     * just before it, cancels every point the faulty team scored afterwards
     * (Rule 7.7.2), undoes personnel changes in that window, then awards the
     * opponent a single point and the next service (Rule 7.7.1.1).
     */
    public function sanctionRotationFault(TeamId $team, ?int $atServiceSeq = null): RotationFaultReport
    {
        [$set] = $this->activeContext($team);

        $faultSeq = $this->locateFaultSeq($team, $atServiceSeq);
        $faultEvent = $this->events[array_key_first(array_filter($this->events, static fn (MatchEvent $e) => $e->seq === $faultSeq))];
        $faultRally = (int) $faultEvent->payload['rally'];

        // 1. Restore the newest snapshot before the fault, then replay the
        //    legal prefix so we hold the exact state at the fault moment.
        $boundary = $this->snapshotBefore($faultSeq);
        $this->restoreSnapshot($boundary);
        $prefixEvents = array_values(array_filter(
            $this->events,
            static fn (MatchEvent $e) => $e->seq > $boundary['afterSeq'] && $e->seq < $faultSeq,
        ));
        foreach ($prefixEvents as $event) {
            $this->applyHistoricalEvent($event, internalReplay: true);
        }

        // 2. Collect what the discarded suffix contains. Rule 7.7.2: the
        //    opponent's points in this window remain valid, only the faulty
        //    team's points are cancelled.
        $suffix = array_values(array_filter($this->events, static fn (MatchEvent $e) => $e->seq >= $faultSeq));
        $cancelledPointSeqs = [];
        $undoneEventSeqs = [];
        $opponentPointsInWindow = 0;
        foreach ($suffix as $event) {
            if ($event->type === MatchEvent::TYPE_POINT && $event->payload['winner'] === $team->value) {
                $cancelledPointSeqs[] = $event->seq;
            } elseif ($event->type === MatchEvent::TYPE_POINT) {
                $opponentPointsInWindow++;
            }
            if (in_array($event->type, [MatchEvent::TYPE_SUBSTITUTION, MatchEvent::TYPE_LIBERO_REPLACEMENT], true)) {
                $undoneEventSeqs[] = $event->seq;
            }
        }

        // 3. Drop the suffix from the log.
        $this->events = array_values(array_filter($this->events, static fn (MatchEvent $e) => $e->seq < $faultSeq));
        $this->snapshots = array_values(array_filter($this->snapshots, static fn (array $s) => $s['afterSeq'] < $faultSeq));

        // 4. Re-instate the opponent's points from the discarded window (they
        //    remain valid per Rule 7.7.2), each as a no-rotation scoring entry,
        //    then award the single sanction point of Rule 7.7.1.1.
        $opponent = $team->opponent();
        $set = $this->sets[$this->currentSet];
        for ($i = 0; $i < $opponentPointsInWindow; $i++) {
            $set->score[$opponent->value]++;
            $set->ralliesCompleted++;
            $this->append(MatchEvent::TYPE_POINT, [
                'winner' => $opponent->value,
                'rally' => $set->ralliesCompleted,
                'rotated' => false,
                'score_after' => $set->score,
                'reinstated' => true,
            ]);
        }

        // The opponent gains the next service; if it was not already the
        // serving team at the fault moment, it rotates once (Rule 7.6.2).
        $rotated = $this->awardPoint($opponent);
        $set->sanctionedFaultSeqs[] = $faultSeq;

        $courtAfter = $this->teamStates[$this->currentSet][$team->value]->court;
        $report = new RotationFaultReport(
            faultyTeam: $team,
            faultEventSeq: $faultSeq,
            faultRallyIndex: $faultRally,
            pointsCancelled: count($cancelledPointSeqs),
            cancelledPointSeqs: $cancelledPointSeqs,
            undoneEventSeqs: $undoneEventSeqs,
            nextServingTeam: $opponent,
            scoreAfter: $set->score,
            courtAfter: $courtAfter,
        );

        $sanctionEvent = $this->append(MatchEvent::TYPE_ROTATION_FAULT, [
            'team' => $team->value,
            'fault_event_seq' => $faultSeq,
            'fault_rally' => $faultRally,
            'points_cancelled' => $report->pointsCancelled,
            'cancelled_point_seqs' => $cancelledPointSeqs,
            'undone_event_seqs' => $undoneEventSeqs,
            'opponent_rotated' => $rotated,
            'reinstated_opponent_points' => $opponentPointsInWindow,
            'score_after' => $set->score,
            'serving_team_after' => $set->servingTeam->value,
            'rallies_completed_after' => $set->ralliesCompleted,
            'court_after' => $this->teamStates[$this->currentSet][$team->value]->court,
            'opponent_court_after' => $this->teamStates[$this->currentSet][$opponent->value]->court,
            'team_state_after' => $this->serializeTeamState($team),
            'opponent_state_after' => $this->serializeTeamState($opponent),
        ]);
        $this->takeSnapshot($sanctionEvent->seq);
        $this->checkSetEnd($sanctionEvent->seq);

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTeamState(TeamId $team): array
    {
        $state = $this->teamStates[$this->currentSet][$team->value];
        return [
            'court' => $state->court,
            'substitutions_used' => $state->substitutionsUsed,
            'substitution_history' => $state->substitutionHistory,
            'used_in_substitution' => $state->usedInSubstitution,
            'exceptional_removed' => $state->exceptionalRemoved,
            'acting_libero' => $state->actingLibero,
            'libero_position' => $state->liberoPosition?->value,
            'libero_regular_replacement' => $state->liberoRegularReplacement,
            'libero_pending_rally_gap' => $state->liberoReplacementPendingRally,
            'libero_must_exit_front_row' => $state->liberoMustExitFrontRow,
        ];
    }

    // ------------------------------------------------------------------
    // Projections
    // ------------------------------------------------------------------

    /**
     * Jersey number of the player currently entitled to serve for a team
     * (the player occupying position 1), or null outside an active set.
     */
    public function currentServer(TeamId $team): ?int
    {
        if ($this->currentSet === null || !isset($this->teamStates[$this->currentSet][$team->value])) {
            return null;
        }
        return $this->teamStates[$this->currentSet][$team->value]->playerAt(Position::P1);
    }

    /**
     * @return list<MatchEvent>
     */
    public function events(): array
    {
        return $this->events;
    }

    public function snapshot(): MatchSnapshot
    {
        $setsData = [];
        foreach ($this->sets as $index => $set) {
            $teamData = [];
            foreach ($this->teamStates[$index] as $teamValue => $state) {
                $teamData[$teamValue] = [
                    'court' => $state->court,
                    'acting_libero' => $state->actingLibero,
                    'libero_position' => $state->liberoPosition?->value,
                    'libero_regular_replacement' => $state->liberoRegularReplacement,
                    'libero_pending_rally_gap' => $state->liberoReplacementPendingRally,
                    'libero_must_exit_front_row' => $state->liberoMustExitFrontRow,
                    'substitutions_used' => $state->substitutionsUsed,
                    'substitution_history' => $state->substitutionHistory,
                ];
            }
            $setsData[$index] = [
                'target_points' => $set->targetPoints,
                'score' => $set->score,
                'serving_team' => $set->servingTeam?->value,
                'ball_out_of_play' => $set->ballOutOfPlay,
                'ended' => $set->ended,
                'rallies_completed' => $set->ralliesCompleted,
                'teams' => $teamData,
            ];
        }

        return new MatchSnapshot([
            'current_set' => $this->currentSet,
            'match_ended' => $this->matchEnded,
            'sets' => $setsData,
            'event_count' => count($this->events),
        ]);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @return array{0: SetState, 1: TeamSetState}
     */
    private function activeContext(TeamId $team): array
    {
        if ($this->currentSet === null || !isset($this->sets[$this->currentSet])) {
            throw new RulesViolation(RulesViolation::CODE_SET_NOT_ACTIVE, 'No set is in progress', '7.3');
        }
        $set = $this->sets[$this->currentSet];
        if ($set->ended) {
            throw new RulesViolation(RulesViolation::CODE_SET_ENDED, 'This set has ended', '6.2');
        }
        return [$set, $this->teamStates[$this->currentSet][$team->value]];
    }

    private function assertRegistered(TeamId $team, int $player): void
    {
        if (!$this->rosters[$team->value]->isRegistered($player)) {
            throw new RulesViolation(
                RulesViolation::CODE_PLAYER_NOT_REGISTERED,
                "Player #$player is not registered for team {$team->value}",
                '4.1.3',
                ['player' => $player],
            );
        }
    }

    /**
     * Apply the scoring consequences of a rally (or a sanction point).
     * Returns true when the scoring team rotated (side-out).
     */
    private function awardPoint(TeamId $winner): bool
    {
        $set = $this->sets[$this->currentSet];
        $states = $this->teamStates[$this->currentSet];

        // A completed rally resets the Libero replacement gap (Rule 19.3.2.1).
        // Done BEFORE rotation: a side-out that rotates the acting Libero into
        // a front-row position sets liberoMustExitFrontRow, which must survive
        // this reset so the forced replacement (the rule's own exception) can
        // happen without another completed rally in between.
        foreach (TeamId::cases() as $team) {
            $states[$team->value]->liberoReplacementPendingRally = false;
        }

        $set->score[$winner->value]++;
        $rotated = false;
        if ($set->servingTeam !== $winner) {
            // Side-out: the new serving team rotates before serving (Rule 7.6.2).
            $states[$winner->value]->rotate();
            $set->servingTeam = $winner;
            $rotated = true;
        }

        $set->ballOutOfPlay = true;
        $set->lastServer = null;
        $set->ralliesCompleted++;
        return $rotated;
    }

    private function checkSetEnd(int $seq): void
    {
        $set = $this->sets[$this->currentSet];
        if (!$set->isSetPointReached()) {
            return;
        }
        $set->ended = true;
        $this->append(MatchEvent::TYPE_SET_END, [
            'final_score' => $set->score,
        ]);

        $won = ['A' => 0, 'B' => 0];
        foreach ($this->sets as $finishedSet) {
            if ($finishedSet->ended) {
                $winner = array_keys($finishedSet->score, max($finishedSet->score), true)[0];
                $won[$winner]++;
            }
        }
        if ($won['A'] === 3 || $won['B'] === 3 || $this->currentSet === 5) {
            $this->matchEnded = true;
        }
    }

    private function locateFaultSeq(TeamId $team, ?int $atServiceSeq): int
    {
        $set = $this->sets[$this->currentSet];
        $candidates = [];
        foreach ($set->serviceHits as $hit) {
            if ($hit['team'] !== $team->value) {
                continue;
            }
            if (in_array($hit['seq'], $set->sanctionedFaultSeqs, true)) {
                continue;
            }
            $event = $this->eventBySeq($hit['seq']);
            if ($event !== null && $event->payload['valid'] === false) {
                $candidates[] = $hit['seq'];
            }
        }
        if ($candidates === []) {
            throw new RulesViolation(
                RulesViolation::CODE_WRONG_SERVER,
                "No unsanctioned rotational fault is recorded for team {$team->value}",
                '7.7',
            );
        }
        if ($atServiceSeq !== null) {
            if (!in_array($atServiceSeq, $candidates, true)) {
                throw new RulesViolation(
                    RulesViolation::CODE_WRONG_SERVER,
                    "Service event #$atServiceSeq is not a recorded unsanctioned rotational fault",
                    '7.7',
                );
            }
            return $atServiceSeq;
        }
        return min($candidates);
    }

    /**
     * @return array<int, int>
     */
    private function substitutionPartnerMap(TeamSetState $state): array
    {
        $map = [];
        foreach ($state->substitutionHistory as $swap) {
            if (!($swap['exceptional'] ?? false)) {
                $map[$swap['out']] = $swap['in'];
                $map[$swap['in']] = $swap['out'];
            }
        }
        return $map;
    }

    /**
     * @return array<int, int>
     */
    private function substitutionAppearances(TeamSetState $state): array
    {
        $counts = [];
        foreach ($state->substitutionHistory as $swap) {
            if (!($swap['exceptional'] ?? false)) {
                $counts[$swap['out']] = ($counts[$swap['out']] ?? 0) + 1;
                $counts[$swap['in']] = ($counts[$swap['in']] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /**
     * @param array<int, int> $court
     */
    private function positionInCourt(array $court, int $player): int
    {
        $position = array_search($player, $court, true);
        if ($position === false) {
            throw new RulesViolation(RulesViolation::CODE_PAIR_MISMATCH, "Player #$player is not on court", '15.5.1');
        }
        return (int) $position;
    }

    private function append(string $type, array $payload): MatchEvent
    {
        $this->seq++;
        $event = new MatchEvent($this->seq, $this->currentSet ?? 0, $type, $payload, $this->clock->now());
        $this->events[] = $event;
        return $event;
    }

    private function eventBySeq(int $seq): ?MatchEvent
    {
        foreach ($this->events as $event) {
            if ($event->seq === $seq) {
                return $event;
            }
        }
        return null;
    }

    private function takeSnapshot(int $afterSeq): void
    {
        // Deep copies are essential: the snapshot is a restore point that must
        // not mutate when the live state keeps evolving.
        $teams = [];
        foreach ($this->teamStates[$this->currentSet] as $teamValue => $teamState) {
            $teams[$teamValue] = $teamState->snapshot();
        }
        $this->snapshots[] = [
            'afterSeq' => $afterSeq,
            'set' => $this->sets[$this->currentSet]->snapshot(),
            'teams' => $teams,
        ];
    }

    /**
     * @return array{afterSeq: int, set: SetState, teams: array<value-of<TeamId>, TeamSetState>}
     */
    private function snapshotBefore(int $seq): array
    {
        $chosen = null;
        foreach ($this->snapshots as $snapshot) {
            if ($snapshot['afterSeq'] < $seq) {
                $chosen = $snapshot;
            }
        }
        if ($chosen === null) {
            throw new \LogicException("No state snapshot exists before event $seq");
        }
        return $chosen;
    }

    private function restoreSnapshot(array $snapshot): void
    {
        $setIndex = $snapshot['set']->setIndex;
        $this->currentSet = $setIndex;
        $this->sets[$setIndex] = $snapshot['set']->snapshot();
        $teams = [];
        foreach ($snapshot['teams'] as $teamValue => $teamState) {
            $teams[$teamValue] = $teamState->snapshot();
        }
        $this->teamStates[$setIndex] = $teams;
    }

    /**
     * Replay one historical event onto current state. Used both for rebuilding
     * an engine from its log and for replaying the legal prefix during a
     * late-discovered rotation fault.
     */
    private function applyHistoricalEvent(MatchEvent $event, bool $internalReplay = false): void
    {
        // Keep sequence numbering faithful to the original log.
        $this->seq = max($this->seq, $event->seq);

        switch ($event->type) {
            case MatchEvent::TYPE_LINEUP:
                $team = TeamId::from($event->payload['team']);
                $this->pendingLineUps[$team->value] = new LineUp(
                    $event->payload['players_by_position'],
                    $this->rosters[$team->value],
                );
                break;

            case MatchEvent::TYPE_SET_START:
                $this->replaySetStart($event);
                break;

            case MatchEvent::TYPE_SERVICE_HIT:
                $this->replayServiceHit($event);
                break;

            case MatchEvent::TYPE_POINT:
                // Set-end handling is driven by the dedicated TYPE_SET_END
                // event recorded right after the decisive point.
                $this->awardPoint(TeamId::from($event->payload['winner']));
                break;

            case MatchEvent::TYPE_SUBSTITUTION:
                $this->replaySubstitution($event);
                break;

            case MatchEvent::TYPE_LIBERO_REPLACEMENT:
                $this->replayLiberoReplacement($event);
                break;

            case MatchEvent::TYPE_ROTATION_FAULT:
                $this->replayRotationFault($event);
                break;

            case MatchEvent::TYPE_SET_END:
                $this->sets[$this->currentSet]->ended = true;
                break;
        }

        if (!$internalReplay) {
            $this->events[] = $event;
        }
    }

    private function replaySetStart(MatchEvent $event): void
    {
        $setIndex = (int) $event->setIndex;
        $target = (int) $event->payload['target_points'];
        $set = new SetState($setIndex, $target);
        $set->servingTeam = TeamId::from($event->payload['first_server']);

        $states = [];
        foreach (TeamId::cases() as $team) {
            $lineUp = $this->pendingLineUps[$team->value];
            $state = new TeamSetState($team, $this->rosters[$team->value]);
            $state->lineUp = $lineUp;
            foreach (Position::cases() as $position) {
                $state->court[$position->value] = $lineUp->playerAt($position);
            }
            $states[$team->value] = $state;
        }

        $this->sets[$setIndex] = $set;
        $this->teamStates[$setIndex] = $states;
        $this->currentSet = $setIndex;
        $this->pendingLineUps = [];
        $snapshotTeams = [];
        foreach ($states as $teamValue => $teamState) {
            $snapshotTeams[$teamValue] = $teamState->snapshot();
        }
        $this->snapshots[] = [
            'afterSeq' => $event->seq,
            'set' => $set->snapshot(),
            'teams' => $snapshotTeams,
        ];
    }

    private function replayServiceHit(MatchEvent $event): void
    {
        $setIndex = (int) $event->setIndex;
        $set = $this->sets[$setIndex];
        $team = TeamId::from($event->payload['team']);
        $set->ballOutOfPlay = false;
        $set->lastServer = (int) $event->payload['player'];
        $set->lastServingTeam = $team;
        $set->serviceHits[] = [
            'seq' => $event->seq,
            'team' => $team->value,
            'player' => (int) $event->payload['player'],
            'rally' => (int) $event->payload['rally'],
        ];
    }

    private function replaySubstitution(MatchEvent $event): void
    {
        $state = $this->teamStates[$event->setIndex][$event->payload['team']];
        $position = (int) $event->payload['position'];
        $state->court[$position] = (int) $event->payload['incoming'];
        $state->substitutionHistory[] = [
            'out' => (int) $event->payload['outgoing'],
            'in' => (int) $event->payload['incoming'],
            'position' => $position,
            'exceptional' => (bool) ($event->payload['exceptional'] ?? false),
        ];
        $state->usedInSubstitution[] = (int) $event->payload['outgoing'];
        $state->usedInSubstitution[] = (int) $event->payload['incoming'];
        if (empty($event->payload['exceptional'])) {
            $state->substitutionsUsed = (int) $event->payload['substitutions_used'];
        } else {
            $state->exceptionalRemoved[] = (int) $event->payload['outgoing'];
        }
    }

    private function replayLiberoReplacement(MatchEvent $event): void
    {
        $state = $this->teamStates[$event->setIndex][$event->payload['team']];
        $position = Position::from((int) $event->payload['position']);
        $entering = (int) $event->payload['entering'];
        $leaving = (int) $event->payload['leaving'];
        $kind = $event->payload['kind'];

        if ($kind === 'libero_in') {
            $state->court[$position->value] = $entering;
            $state->actingLibero = $entering;
            $state->liberoPosition = $position;
            $state->liberoRegularReplacement = $leaving;
            $state->liberoMustExitFrontRow = false;
        } elseif ($kind === 'libero_out') {
            $state->court[$position->value] = $entering;
            $state->actingLibero = null;
            $state->liberoPosition = null;
            $state->liberoRegularReplacement = null;
            $state->liberoMustExitFrontRow = false;
        } else { // libero_switch: second Libero takes over the same position.
            $state->court[$position->value] = $entering;
            $state->actingLibero = $entering;
        }
        $state->liberoReplacementPendingRally = true;
    }

    private function replayRotationFault(MatchEvent $event): void
    {
        $set = $this->sets[$event->setIndex];
        $faultyTeam = TeamId::from($event->payload['team']);
        $opponent = $faultyTeam->opponent();

        // Re-instate the opponent points that remained valid inside the
        // cancelled window (Rule 7.7.2), then the sanction point.
        $reinstated = (int) ($event->payload['reinstated_opponent_points'] ?? 0);
        for ($i = 0; $i < $reinstated; $i++) {
            $set->score[$opponent->value]++;
            $set->ralliesCompleted++;
        }
        $set->score[$opponent->value]++;
        if (!empty($event->payload['opponent_rotated'])) {
            $this->teamStates[$event->setIndex][$opponent->value]->rotate();
        }
        $set->servingTeam = TeamId::from($event->payload['serving_team_after']);
        $set->ballOutOfPlay = true;
        $set->lastServer = null;
        $set->ralliesCompleted = (int) $event->payload['rallies_completed_after'];
        $set->score = $event->payload['score_after'];
        $set->sanctionedFaultSeqs[] = (int) $event->payload['fault_event_seq'];

        $this->restoreTeamState($event->payload['team_state_after'], $faultyTeam, $event->setIndex);
        $this->restoreTeamState($event->payload['opponent_state_after'], $opponent, $event->setIndex);

        $snapshotTeams = [];
        foreach ($this->teamStates[$event->setIndex] as $teamValue => $teamState) {
            $snapshotTeams[$teamValue] = $teamState->snapshot();
        }
        $this->snapshots[] = [
            'afterSeq' => $event->seq,
            'set' => $set->snapshot(),
            'teams' => $snapshotTeams,
        ];
    }

    private function restoreTeamState(array $data, TeamId $team, int $setIndex): void
    {
        $state = $this->teamStates[$setIndex][$team->value];
        $state->court = $data['court'];
        $state->substitutionsUsed = $data['substitutions_used'];
        $state->substitutionHistory = $data['substitution_history'];
        $state->usedInSubstitution = $data['used_in_substitution'];
        $state->exceptionalRemoved = $data['exceptional_removed'];
        $state->actingLibero = $data['acting_libero'];
        $state->liberoPosition = $data['libero_position'] !== null
            ? Position::from($data['libero_position'])
            : null;
        $state->liberoRegularReplacement = $data['libero_regular_replacement'];
        $state->liberoReplacementPendingRally = $data['libero_pending_rally_gap'];
        $state->liberoMustExitFrontRow = $data['libero_must_exit_front_row'];
    }
}
