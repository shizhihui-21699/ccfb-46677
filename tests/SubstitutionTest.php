<?php

declare(strict_types=1);

namespace Volley\Tests;

use Volley\Engine\MatchEngine;
use Volley\Model\TeamId;
use Volley\Rules\RulesViolation;

final class SubstitutionTest extends EngineTestCase
{
    private MatchEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = $this->makeEngine();
        $this->startDefaultSet($this->engine, TeamId::A);
    }

    /** A serves and wins: no rotation, ball returns out of play. */
    private function completeRally(): void
    {
        $this->engine->recordServiceHit(TeamId::A, 1);
        $this->engine->recordPoint(TeamId::A);
    }

    private function teamA(): array
    {
        return $this->engine->snapshot()->toArray()['sets'][1]['teams']['A'];
    }

    public function testSubstitutionChargesOneOfSixAndSwapsCourtPosition(): void
    {
        $this->engine->substitute(TeamId::A, 4, 7);

        $teamA = $this->teamA();
        self::assertSame(1, $teamA['substitutions_used']);
        self::assertSame(7, $teamA['court'][4]);
        self::assertNotContains(4, $teamA['court']);
    }

    public function testSeventhRegularSubstitutionIsRejected(): void
    {
        // Three full swap cycles = six charged substitutions (Rule 15.1).
        $cycle = static function (int $starter, int $sub) use (&$cycle): void {
        };
        unset($cycle);

        $this->engine->substitute(TeamId::A, 1, 7);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 7, 1);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 2, 8);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 8, 2);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 3, 9);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 9, 3);
        self::assertSame(6, $this->teamA()['substitutions_used']);

        try {
            $this->engine->substitute(TeamId::A, 4, 10);
            self::fail('Expected substitution limit violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_SUBSTITUTION_LIMIT, $e->violationCode());
        }
    }

    public function testPlayerMayOnlySwapWithSamePartner(): void
    {
        $this->engine->substitute(TeamId::A, 4, 7); // #4 <-> #7
        $this->completeRally();

        // #7 can only be replaced by #4 (Rule 15.6.2), not #8.
        try {
            $this->engine->substitute(TeamId::A, 7, 8);
            self::fail('Expected pair mismatch violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_PAIR_MISMATCH, $e->violationCode());
        }

        // The legal swap-back works and restores #4.
        $this->engine->substitute(TeamId::A, 7, 4);
        self::assertSame(4, $this->teamA()['court'][4]);
        self::assertSame(2, $this->teamA()['substitutions_used']);
    }

    public function testPlayerMayOnlyLeaveAndReenterOnce(): void
    {
        $this->engine->substitute(TeamId::A, 4, 7);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 7, 4); // swap-back: both appearances exhausted
        $this->completeRally();

        try {
            $this->engine->substitute(TeamId::A, 4, 7);
            self::fail('Expected already-used violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_PLAYER_ALREADY_USED, $e->violationCode());
        }
    }

    public function testSubstitutionDuringRallyRejected(): void
    {
        $this->engine->recordServiceHit(TeamId::A, 1);

        $this->expectException(RulesViolation::class);
        $this->engine->substitute(TeamId::A, 4, 7);
    }

    public function testLiberoCannotEnterViaRegularSubstitution(): void
    {
        try {
            $this->engine->substitute(TeamId::A, 4, 11); // #11 is a Libero
            self::fail('Expected Libero violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LIBERO_NOT_VIA_SUBSTITUTION, $e->violationCode());
        }
    }

    public function testMultiplePairsInOneRequestAreAtomic(): void
    {
        // Pair 1 legal, pair 2 reuses the same incoming player -> illegal.
        try {
            $this->engine->substituteMany(TeamId::A, [[4, 7], [5, 7]]);
            self::fail('Expected pair mismatch');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_PAIR_MISMATCH, $e->violationCode());
        }

        // Nothing was applied: still 0 substitutions and original court.
        $teamA = $this->teamA();
        self::assertSame(0, $teamA['substitutions_used']);
        self::assertSame(4, $teamA['court'][4]);
        self::assertSame(5, $teamA['court'][5]);
    }

    public function testExceptionalSubstitutionBypassesLimitsAndIsNotCharged(): void
    {
        // Exhaust the six regular substitutions with three swap cycles.
        $this->engine->substitute(TeamId::A, 1, 7);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 7, 1);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 2, 8);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 8, 2);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 3, 9);
        $this->completeRally();
        $this->engine->substitute(TeamId::A, 9, 3);
        self::assertSame(6, $this->teamA()['substitutions_used']);

        // A regular seventh is refused...
        try {
            $this->engine->substitute(TeamId::A, 4, 10);
            self::fail('Expected limit violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_SUBSTITUTION_LIMIT, $e->violationCode());
        }

        // ...but an exceptional substitution for injury is allowed (Rule 15.7)
        // and is not counted as a regular substitution.
        $this->engine->substitute(TeamId::A, 4, 10, exceptional: true);
        $teamA = $this->teamA();
        self::assertSame(6, $teamA['substitutions_used']);
        self::assertSame(10, $teamA['court'][4]);
    }
}
