<?php

declare(strict_types=1);

namespace Volley\Tests;

use Volley\Engine\MatchEngine;
use Volley\Model\MatchEvent;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;

final class EventReplayTest extends EngineTestCase
{
    public function testEngineRebuiltFromLogHasIdenticalState(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::A);
        $engine->substitute(TeamId::A, 4, 7);
        // Libero replaces a B back-row player while B is still in its starting
        // positions (no rotation yet), so P5 is a legal back-row slot.
        $engine->liberoReplace(TeamId::B, 11, 5);
        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::B); // side-out: B rotates, Libero P5 -> P4
        // B is forced to resolve its front-row Libero before serving again.
        $engine->liberoReplace(TeamId::B, 5, 11);
        $engine->recordServiceHit(TeamId::B, 2);
        $engine->recordPoint(TeamId::A); // A side-out, no B rotation this rally

        $events = $engine->events();
        $rosterA = new TeamRoster(TeamId::A, range(1, 12), [11, 12]);
        $rosterB = new TeamRoster(TeamId::B, range(1, 12), [11, 12]);
        $rebuilt = MatchEngine::replay($rosterA, $rosterB, $events);

        self::assertEquals($engine->snapshot()->toArray(), $rebuilt->snapshot()->toArray());
        self::assertSame(count($events), count($rebuilt->events()));
    }

    public function testEventsRoundTripThroughArrays(): void
    {
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);
        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::A);

        $decoded = array_map(
            static fn (MatchEvent $e) => MatchEvent::fromArray($e->toArray()),
            $engine->events(),
        );
        self::assertEquals($engine->events(), $decoded);
    }

    public function testRotationFaultWindowUndoesPersonnelChanges(): void
    {
        // Casebook 2.3: after rectification the team reverts to as close to
        // its original line-up as possible; substitutions inside the
        // cancelled window are undone.
        $engine = $this->makeEngine();
        $this->startDefaultSet($engine, TeamId::A);

        $engine->recordServiceHit(TeamId::A, 1);
        $engine->recordPoint(TeamId::A); // 1-0, correct

        $fault = $engine->recordServiceHit(TeamId::A, 6); // wrong server
        $engine->recordPoint(TeamId::A); // faulty point, 2-0

        // A substitution and a Libero replacement happen inside the faulty window.
        $sub = $engine->substitute(TeamId::A, 4, 7);
        $libero = $engine->liberoReplace(TeamId::A, 11, 5);

        // Another rally in the window.
        $engine->recordServiceHit(TeamId::A, 6);
        $engine->recordPoint(TeamId::B); // B's point stays valid

        $report = $engine->sanctionRotationFault(TeamId::A);

        self::assertSame($fault->eventSeq, $report->faultEventSeq);
        self::assertContains($sub->seq, $report->undoneEventSeqs);
        self::assertContains($libero->seq, $report->undoneEventSeqs);

        // Court restored to the line-up as it was just before the fault.
        $courtA = $engine->snapshot()->toArray()['sets'][1]['teams']['A']['court'];
        self::assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6], $courtA);
        self::assertSame(0, $engine->snapshot()->toArray()['sets'][1]['teams']['A']['substitutions_used']);
        self::assertNull($engine->snapshot()->toArray()['sets'][1]['teams']['A']['acting_libero']);

        // A's faulty point cancelled; B's point + sanction point remain.
        self::assertSame(['A' => 1, 'B' => 2], $report->scoreAfter);

        // Play can continue normally on the rebuilt state.
        $engine->recordServiceHit(TeamId::B, 2);
        $engine->recordPoint(TeamId::B);
        self::assertSame(['A' => 1, 'B' => 3], $engine->snapshot()->toArray()['sets'][1]['score']);
    }
}
