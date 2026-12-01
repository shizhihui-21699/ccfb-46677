<?php

declare(strict_types=1);

namespace Volley\Tests;

use Volley\Model\LineUp;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;
use Volley\Rules\RulesViolation;

final class LineUpTest extends EngineTestCase
{
    public function testLineUpRejectsLibero(): void
    {
        $roster = new TeamRoster(TeamId::A, range(1, 12), [11, 12]);
        $this->expectException(RulesViolation::class);
        new LineUp([1 => 11, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6], $roster);
    }

    public function testLineUpRejectsUnknownPlayer(): void
    {
        $roster = new TeamRoster(TeamId::A, range(1, 12), [11, 12]);
        try {
            new LineUp([1 => 99, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6], $roster);
            self::fail('Expected registration violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_PLAYER_NOT_REGISTERED, $e->violationCode());
        }
    }

    public function testRosterRejectsDuplicateNumbers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TeamRoster(TeamId::A, [1, 1, 2, 3, 4, 5]);
    }

    public function testAtMostTwoLiberos(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TeamRoster(TeamId::A, range(1, 8), [1, 2, 3]);
    }

    public function testSetCannotStartWithoutBothLineUps(): void
    {
        $engine = $this->makeEngine();
        $engine->submitLineUp(TeamId::A, [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6]);

        try {
            $engine->startSet(TeamId::A);
            self::fail('Expected missing line-up violation');
        } catch (RulesViolation $e) {
            self::assertSame(RulesViolation::CODE_LINEUP_NOT_SUBMITTED, $e->violationCode());
        }
    }
}
