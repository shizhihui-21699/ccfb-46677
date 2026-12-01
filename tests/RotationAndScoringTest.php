<?php

declare(strict_types=1);

namespace Volley\Tests;

use Volley\Engine\MatchEngine;
use Volley\Model\Position;
use Volley\Model\TeamId;
use Volley\Rules\RulesViolation;

final class RotationAndScoringTest extends EngineTestCase
{
    public function testServingTeamKeepsServerAndScores(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        // A1 serves (position 1 at set start) and wins the rally.
        $hit = $engine->recordServiceHit(TeamId::A, 1);
        self::assertTrue($hit->valid);
        $engine->recordPoint(TeamId::A);

        $snapshot = $engine->snapshot()->toArray();
        self::assertSame(['A' => 1, 'B' => 0], $snapshot['sets'][1]['score']);
        self::assertSame('A', $snapshot['sets'][1]['serving_team']);
        // No rotation: A1 stays in position 1 and serves again.
        self::assertSame(1, $snapshot['sets'][1]['teams']['A']['court'][1]);
    }

    public function testSideOutRotatesBeforeServing(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::B); // B side-out: B rotates, B serves

        $snapshot = $engine->snapshot()->toArray();
        self::assertSame(['A' => 0, 'B' => 1], $snapshot['sets'][1]['score']);
        self::assertSame('B', $snapshot['sets'][1]['serving_team']);
        // Rule 7.6.2: position 2 player rotates into position 1 to serve.
        self::assertSame(2, $snapshot['sets'][1]['teams']['B']['court'][1]);

        $hit = $engine->recordServiceHit(TeamId::B, 2);
        self::assertTrue($hit->valid);
    }

    public function testWrongServerIsFlaggedButRallyCompletes(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        // After a B side-out, A's next service must come from the rotated
        // line-up. First build a side-out.
        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::B);
        $engine->recordServiceHit(TeamId::B, 2);
        $engine->recordPoint(TeamId::A); // A side-out, A rotates: player 2 -> P1

        // A must serve with the player now in position 1 (starter #2).
        $expected = $engine->snapshot()->toArray()['sets'][1]['teams']['A']['court'][1];
        self::assertSame(2, $expected);

        $wrongHit = $engine->recordServiceHit(TeamId::A, 1); // #1 is wrong
        self::assertFalse($wrongHit->valid);
        self::assertSame(2, $wrongHit->expectedServer);

        // The rally still completes (Rule 7.7.1.1: single point regardless).
        $engine->recordPoint(TeamId::A); // faulty team "wins" the rally
        // A already scored once on the side-out; this faulty rally adds a
        // second point that will have to be cancelled when the fault is called.
        self::assertSame(2, $engine->snapshot()->toArray()['sets'][1]['score']['A']);
        self::assertSame(1, $engine->snapshot()->toArray()['sets'][1]['score']['B']);

        // Once sanctioned, the faulty A point is cancelled while A's earlier
        // legal point and B's point both stand; B then gets the sanction point.
        $report = $engine->sanctionRotationFault(TeamId::A);
        self::assertSame(['A' => 1, 'B' => 2], $report->scoreAfter);
    }

    public function testImmediateRotationFaultCancelsFaultyTeamsPointsAndAwardsSinglePoint(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        // A builds a 3-0 lead with the correct server.
        for ($i = 0; $i < 3; $i++) {
            $engine->recordServiceHit(TeamId::A, 1);
            $engine->recordPoint(TeamId::A);
        }

        // Wrong server (#6 instead of #1), detected immediately at the hit.
        $faultHit = $engine->recordServiceHit(TeamId::A, 6);
        self::assertFalse($faultHit->valid);
        $engine->recordPoint(TeamId::A); // faulty team even wins this rally

        $report = $engine->sanctionRotationFault(TeamId::A);

        self::assertSame($faultHit->eventSeq, $report->faultEventSeq);
        // Only points scored AFTER the fault are cancelled (Rule 7.7.2).
        self::assertSame(1, $report->pointsCancelled);
        self::assertSame(['A' => 3, 'B' => 1], $report->scoreAfter);
        self::assertSame(TeamId::B, $report->nextServingTeam);
    }

    public function testLateDiscoveryRollsBackToExactFaultMoment(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        // Rally 1: A correct, A wins -> 1-0.
        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::A);

        // Rally 2: A serves with wrong server #5 (rotational fault, unnoticed).
        $faultHit = $engine->recordServiceHit(TeamId::A, 5);
        self::assertFalse($faultHit->valid);
        $engine->recordPoint(TeamId::A); // 2-0, should be cancelled later

        // Rally 3: A keeps serving (still #5), B wins -> 2-1, B rotates.
        $engine->recordServiceHit(TeamId::A, 5);
        $engine->recordPoint(TeamId::B);

        // Rally 4: B serves correctly, A wins -> 3-1, A rotates.
        $engine->recordServiceHit(TeamId::B, 2);
        $engine->recordPoint(TeamId::A);

        // Now the scorer discovers the rotational fault from rally 2.
        $report = $engine->sanctionRotationFault(TeamId::A);

        self::assertSame($faultHit->eventSeq, $report->faultEventSeq);
        // A's only point after the fault was rally 2; rally 4 was also won by
        // A and must be cancelled too (both are subsequent to the fault).
        self::assertSame(2, $report->pointsCancelled);
        // B's point in rally 3 stays valid, plus the sanction point.
        self::assertSame(['A' => 1, 'B' => 2], $report->scoreAfter);
        // B gets the next service.
        self::assertSame(TeamId::B->value, $engine->snapshot()->toArray()['sets'][1]['serving_team']);

        // The faulty service hit no longer exists in the rebuilt log.
        $seqs = array_map(static fn ($e) => $e->seq, $engine->events());
        self::assertNotContains($faultHit->eventSeq, $seqs);
    }

    public function testSecondFaultAfterSanctionStillDetectable(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        $firstFault = $engine->recordServiceHit(TeamId::A, 6);
        $engine->recordPoint(TeamId::A);
        $engine->sanctionRotationFault(TeamId::A); // B now serves

        // B loses the rally, A rotates and serves correctly once.
        $engine->recordServiceHit(TeamId::B, 2);
        $engine->recordPoint(TeamId::A);
        $engine->recordServiceHit(TeamId::A, 2); // correct after rotation
        $engine->recordPoint(TeamId::A);

        // A then serves with the wrong player again: a new, separate fault.
        $secondFault = $engine->recordServiceHit(TeamId::A, 9);
        self::assertFalse($secondFault->valid);
        $engine->recordPoint(TeamId::A);

        $report = $engine->sanctionRotationFault(TeamId::A);
        self::assertSame($secondFault->eventSeq, $report->faultEventSeq);
        self::assertNotSame($firstFault->eventSeq, $report->faultEventSeq);
    }

    public function testSanctionWithoutFaultThrows(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);
        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::A);

        $this->expectException(RulesViolation::class);
        $engine->sanctionRotationFault(TeamId::A);
    }

    public function testSetRequiresTwoPointLeadAndDecidingSetToFifteen(): void
    {
        $engine = $this->makeEngine();

        // Play sets 1..4 quickly by forcing line-ups and 25-point wins.
        $lineUp = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6];
        $setResults = [TeamId::A, TeamId::B, TeamId::A, TeamId::B];
        foreach ($setResults as $winner) {
            $engine->submitLineUp(TeamId::A, $lineUp);
            $engine->submitLineUp(TeamId::B, $lineUp);
            $engine->startSet(TeamId::A);
            for ($i = 0; $i < 25; $i++) {
                $snapshot = $engine->snapshot()->toArray();
                $server = TeamId::from($snapshot['sets'][$snapshot['current_set']]['serving_team']);
                $engine->recordServiceHit($server, $engine->currentServer($server));
                $engine->recordPoint($winner);
            }
        }

        // Deciding set target is 15 (Rule 6.3.2).
        $engine->submitLineUp(TeamId::A, $lineUp);
        $engine->submitLineUp(TeamId::B, $lineUp);
        $engine->startSet(TeamId::A);
        $snapshot = $engine->snapshot()->toArray();
        self::assertSame(15, $snapshot['sets'][5]['target_points']);

        // 14-14 does not end the set; 16-14 does.
        for ($i = 0; $i < 14; $i++) {
            $this->winRally($engine, TeamId::A);
            $this->winRally($engine, TeamId::B);
        }
        self::assertFalse($engine->snapshot()->toArray()['sets'][5]['ended']);
        $this->winRally($engine, TeamId::A); // 15-14
        self::assertFalse($engine->snapshot()->toArray()['sets'][5]['ended']);
        $this->winRally($engine, TeamId::A); // 16-14
        self::assertTrue($engine->snapshot()->toArray()['sets'][5]['ended']);
        self::assertTrue($engine->snapshot()->toArray()['match_ended']);
    }

    private function winRally(MatchEngine $engine, TeamId $winner): void
    {
        $snapshot = $engine->snapshot()->toArray();
        $setIndex = $snapshot['current_set'];
        $server = TeamId::from($snapshot['sets'][$setIndex]['serving_team']);
        $engine->recordServiceHit($server, $engine->currentServer($server));
        $engine->recordPoint($winner);
    }
}
