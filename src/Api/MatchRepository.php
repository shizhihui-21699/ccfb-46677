<?php

declare(strict_types=1);

namespace Volley\Api;

use Volley\Model\MatchEvent;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;

/**
 * Persistence port. The engine and API only depend on this interface, so a
 * SQL/Redis implementation can replace the file-based one without touching
 * the rules code.
 */
interface MatchRepository
{
    /**
     * @param list<MatchEvent> $events
     */
    public function save(string $matchId, TeamRoster $rosterA, TeamRoster $rosterB, array $events): void;

    /**
     * @return array{0: TeamRoster, 1: TeamRoster, 2: list<MatchEvent>}|null
     */
    public function load(string $matchId): ?array;
}
