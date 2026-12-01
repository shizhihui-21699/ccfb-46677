<?php

declare(strict_types=1);

namespace Volley\Tests;

use PHPUnit\Framework\TestCase;
use Volley\Engine\FixedClock;
use Volley\Engine\MatchEngine;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;
use Volley\Rules\RulesViolation;

/**
 * Shared helpers: two full rosters (12 players, 2 liberos each) and a
 * standard line-up for every set.
 */
abstract class EngineTestCase extends TestCase
{
    protected function makeEngine(): MatchEngine
    {
        $rosterA = new TeamRoster(
            TeamId::A,
            range(1, 12),
            [11, 12],
        );
        $rosterB = new TeamRoster(
            TeamId::B,
            range(1, 12),
            [11, 12],
        );
        return new MatchEngine($rosterA, $rosterB, new FixedClock());
    }

    protected function startDefaultSet(MatchEngine $engine, TeamId $firstServer = TeamId::A): void
    {
        // Position 1..6 starters; liberos 11/12 excluded per Rule 19.3.2.3.
        $lineUp = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6];
        $engine->submitLineUp(TeamId::A, $lineUp);
        $engine->submitLineUp(TeamId::B, $lineUp);
        $engine->startSet($firstServer);
    }

    protected function expectViolation(string $code): RulesViolation
    {
        $exception = $this->expectException(RulesViolation::class);
        return $exception;
    }
}
