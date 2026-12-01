<?php

declare(strict_types=1);

namespace Volley\Tests;

use Volley\Engine\MatchEngine;
use Volley\Model\TeamId;
use Volley\Rules\RulesViolation;

/**
 * Edge cases that combine several rules in one scenario.
 */
final class EdgeCaseTest extends EngineTestCase
{
    private MatchEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = $this->makeEngine();
        $this->startDefaultSet($this->engine, TeamId::A);
    }

    public function testSixSubstitutionsCountedAcrossSwapCycles(): void
    {
        // One full cycle (out then swap-back) consumes two of the six slots.
        $this->engine->substitute(TeamId::A, 1, 7);
        $this->rallyWonByA();
        $this->engine->substitute(TeamId::A, 7, 1);
        $this->rallyWonByA();
        $this->engine->substitute(TeamId::A, 2, 8);
        $this->rallyWonByA();
        $this->engine->substitute(TeamId::A, 8, 2);
        $this->rallyWonByA();
        $this->engine->substitute(TeamId::A, 3, 9);
        $this->rallyWonByA();
        $this->engine->substitute(TeamId::A, 9, 3);

        self::assertSame(6, $this->engine->snapshot()->toArray()['sets'][1]['teams']['A']['substitutions_used']);

        try {
            $this->engine->substitute(TeamId::A, 4, 10);
            self::fail('Expected limit violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_SUBSTITUTION_LIMIT, $e->violationCode());
            self::assertSame(6, $e->context()['used']);
        }
    }

    public function testSecondLiberoCanBeSwappedBackByRegularReplacementPlayer(): void
    {
        // #11 enters for #5 in P5, then #12 takes over as acting Libero.
        $this->engine->liberoReplace(TeamId::A, 11, 5);
        $this->rallyWonByA();
        $this->engine->liberoReplace(TeamId::A, 12, 11);
        self::assertSame(12, $this->engine->snapshot()->toArray()['sets'][1]['teams']['A']['acting_libero']);

        // After another rally the regular replacement player #5 can end the
        // Libero spell regardless of which Libero is acting.
        $this->rallyWonByA();
        $this->engine->liberoReplace(TeamId::A, 5, 12);
        $teamA = $this->engine->snapshot()->toArray()['sets'][1]['teams']['A'];
        self::assertNull($teamA['acting_libero']);
        self::assertSame(5, $teamA['court'][5]);
    }

    public function testPointRejectedBeforeAnyServiceHit(): void
    {
        $this->expectException(RulesViolation::class);
        $this->engine->recordPoint(TeamId::A);
    }

    public function testServiceRejectedFromNonServingTeam(): void
    {
        try {
            $this->engine->recordServiceHit(TeamId::B, 1);
            self::fail('Expected wrong-team violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_WRONG_SERVER, $e->violationCode());
        }
    }

    public function testSubstitutionRejectsUnknownPlayer(): void
    {
        try {
            $this->engine->substitute(TeamId::A, 4, 99);
            self::fail('Expected registration violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_PLAYER_NOT_REGISTERED, $e->violationCode());
        }
    }

    public function testStateAcrossTwoSetsKeepsSetIndependentSubstitutionBudgets(): void
    {
        // Use two substitutions in set 1 and finish it.
        $this->engine->substitute(TeamId::A, 4, 7);
        for ($i = 0; $i < 24; $i++) {
            $this->rallyWonBy(TeamId::A);
        }
        // 25th point ends the set 25-0.
        $this->rallyWonBy(TeamId::A);
        self::assertTrue($this->engine->snapshot()->toArray()['sets'][1]['ended']);

        // Set 2 starts with a fresh budget and fresh line-up.
        $lineUp = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6];
        $this->engine->submitLineUp(TeamId::A, $lineUp);
        $this->engine->submitLineUp(TeamId::B, $lineUp);
        $this->engine->startSet(TeamId::B);

        $teamA = $this->engine->snapshot()->toArray()['sets'][2]['teams']['A'];
        self::assertSame(0, $teamA['substitutions_used']);
        self::assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6], $teamA['court']);

        // The substitute used in set 1 is a fresh option again in set 2.
        $this->engine->substitute(TeamId::A, 4, 7);
        self::assertSame(1, $this->engine->snapshot()->toArray()['sets'][2]['teams']['A']['substitutions_used']);
    }

    public function testMatchEndsAfterThreeSetWins(): void
    {
        $lineUp = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6];
        // Set 1 already active in setUp; A wins it.
        for ($i = 0; $i < 25; $i++) {
            $this->rallyWonBy(TeamId::A);
        }
        foreach ([TeamId::A, TeamId::A] as $winner) {
            $this->engine->submitLineUp(TeamId::A, $lineUp);
            $this->engine->submitLineUp(TeamId::B, $lineUp);
            $this->engine->startSet(TeamId::A);
            for ($i = 0; $i < 25; $i++) {
                $this->rallyWonBy($winner);
            }
        }
        self::assertTrue($this->engine->snapshot()->toArray()['match_ended']);

        // No further set can start once the match is over.
        $this->engine->submitLineUp(TeamId::A, $lineUp);
        $this->engine->submitLineUp(TeamId::B, $lineUp);
        try {
            $this->engine->startSet(TeamId::A);
            self::fail('Expected match-ended violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_SET_ENDED, $e->violationCode());
        }
    }

    private function rallyWonByA(): void
    {
        $this->rallyWonBy(TeamId::A);
    }

    private function rallyWonBy(TeamId $winner): void
    {
        $snapshot = $this->engine->snapshot()->toArray();
        $server = TeamId::from($snapshot['sets'][$snapshot['current_set']]['serving_team']);
        $this->engine->recordServiceHit($server, $this->engine->currentServer($server));
        $this->engine->recordPoint($winner);
    }
}
