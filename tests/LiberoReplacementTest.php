<?php

declare(strict_types=1);

namespace Volley\Tests;

use Volley\Engine\MatchEngine;
use Volley\Model\TeamId;
use Volley\Rules\RulesViolation;

final class LiberoReplacementTest extends EngineTestCase
{
    private MatchEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = $this->makeEngine();
        $this->startDefaultSet($this->engine, TeamId::A);
    }

    private function teamA(): array
    {
        return $this->engine->snapshot()->toArray()['sets'][1]['teams']['A'];
    }

    /** A serves and wins: no rotation, but a completed rally resets the gap. */
    private function completeRally(): void
    {
        $this->engine->recordServiceHit(TeamId::A, 1);
        $this->engine->recordPoint(TeamId::A);
    }

    public function testLiberoReplacesBackRowPlayerAndIsNotCountedAsSubstitution(): void
    {
        $this->engine->liberoReplace(TeamId::A, 11, 5); // Libero #11 in for P5 starter #5

        $teamA = $this->teamA();
        self::assertSame(11, $teamA['acting_libero']);
        self::assertSame(11, $teamA['court'][5]);
        self::assertSame(5, $teamA['libero_regular_replacement']);
        self::assertSame(0, $teamA['substitutions_used']); // Rule 19.3.2.1
    }

    public function testLiberoCannotReplaceFrontRowPlayer(): void
    {
        try {
            $this->engine->liberoReplace(TeamId::A, 11, 4); // P4 is front row
            self::fail('Expected back-row-only violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LIBERO_BACK_ROW_ONLY, $e->violationCode());
        }
    }

    public function testTwoReplacementsNeedACompletedRallyBetweenThem(): void
    {
        $this->engine->liberoReplace(TeamId::A, 11, 5);

        // Immediate swap-back without a completed rally: illegal (Rule 19.3.2.1).
        try {
            $this->engine->liberoReplace(TeamId::A, 5, 11);
            self::fail('Expected rally-gap violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LIBERO_REPLACEMENT_RALLY, $e->violationCode());
        }

        // After one completed rally the replacement out is allowed.
        $this->completeRally();
        $this->engine->liberoReplace(TeamId::A, 5, 11);
        self::assertNull($this->teamA()['acting_libero']);
        self::assertSame(5, $this->teamA()['court'][5]);
    }

    public function testActingLiberoCanOnlyBeReplacedByRegularReplacementOrSecondLibero(): void
    {
        $this->engine->liberoReplace(TeamId::A, 11, 5);
        $this->completeRally();

        // Starter #6 is not the regular replacement player for P5.
        try {
            $this->engine->liberoReplace(TeamId::A, 6, 11);
            self::fail('Expected illegal pair violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LIBERO_ILLEGAL_PAIR, $e->violationCode());
        }

        // The second Libero #12 may take over directly (Rule 19.3.2.2).
        $this->engine->liberoReplace(TeamId::A, 12, 11);
        $teamA = $this->teamA();
        self::assertSame(12, $teamA['acting_libero']);
        self::assertSame(12, $teamA['court'][5]);
        self::assertSame(5, $teamA['libero_regular_replacement']);
    }

    public function testLiberoRotatedToFrontRowForcesReplacementWithoutRallyGap(): void
    {
        // Libero #11 replaces P5 starter #5.
        $this->engine->liberoReplace(TeamId::A, 11, 5);

        // B wins the rally and serves; A has not rotated yet so the Libero
        // stays in P5.
        $this->engine->recordServiceHit(TeamId::A, 1);
        $this->engine->recordPoint(TeamId::B);
        self::assertSame(5, $this->teamA()['libero_position']);

        // A side-outs: A rotates clockwise and the Libero moves P5 -> P4,
        // a front-row position, so the replacement out becomes forced.
        $this->engine->recordServiceHit(TeamId::B, 2);
        $this->engine->recordPoint(TeamId::A);
        $teamA = $this->teamA();
        self::assertTrue($teamA['libero_must_exit_front_row']);
        self::assertSame(4, $teamA['libero_position']);

        // A cannot serve until the front-row Libero is resolved.
        try {
            $this->engine->recordServiceHit(TeamId::A, $this->engine->currentServer(TeamId::A));
            self::fail('Expected forced Libero replacement');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LIBERO_BACK_ROW_ONLY, $e->violationCode());
        }

        // The forced replacement is exempt from the completed-rally gap
        // (Rule 19.3.2.1 exception: a rotation moved the Libero to P4).
        $this->engine->liberoReplace(TeamId::A, 5, 11);
        self::assertNull($this->teamA()['acting_libero']);
    }

    public function testLiberoCannotServe(): void
    {
        // Libero #11 replaces the P1 player, so it physically occupies the
        // serving position. Rule 19.3.1.3 still forbids the Libero serving.
        $this->engine->liberoReplace(TeamId::A, 11, 1);
        self::assertSame(11, $this->engine->currentServer(TeamId::A));

        try {
            $this->engine->recordServiceHit(TeamId::A, 11);
            self::fail('Expected Libero-cannot-serve violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LIBERO_CANNOT_SERVE, $e->violationCode());
        }
    }

    public function testReplacementDuringRallyRejected(): void
    {
        $this->engine->recordServiceHit(TeamId::A, 1);
        $this->expectException(RulesViolation::class);
        $this->engine->liberoReplace(TeamId::A, 11, 5);
    }
}
