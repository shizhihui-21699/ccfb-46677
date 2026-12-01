<?php

declare(strict_types=1);

namespace Volley\Api;

use Volley\Model\MatchEvent;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;

/**
 * File-backed repository: one JSON document per match, containing the two
 * rosters and the append-only event log. Rebuilding state means replaying
 * that log, so no derived state needs to be stored or migrated.
 *
 * An atomic rename makes each save crash-safe; flock serializes concurrent
 * writers for the same match, which is enough for a single recording desk.
 */
final class JsonFileMatchRepository implements MatchRepository
{
    public function __construct(
        private readonly string $dataDir,
    ) {
        if (!is_dir($this->dataDir) && !mkdir($this->dataDir, 0775, true) && !is_dir($this->dataDir)) {
            throw new \RuntimeException("Cannot create data directory {$this->dataDir}");
        }
    }

    public function save(string $matchId, TeamRoster $rosterA, TeamRoster $rosterB, array $events): void
    {
        $path = $this->pathFor($matchId);
        $payload = [
            'match_id' => $matchId,
            'rosters' => [
                'A' => ['players' => $rosterA->playerNumbers, 'liberos' => $rosterA->liberoNumbers],
                'B' => ['players' => $rosterB->playerNumbers, 'liberos' => $rosterB->liberoNumbers],
            ],
            'events' => array_map(static fn (MatchEvent $e) => $e->toArray(), $events),
        ];

        $handle = fopen($path . '.lock', 'c+');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open lock file for match $matchId");
        }
        try {
            flock($handle, LOCK_EX);
            $tmp = $path . '.tmp';
            file_put_contents($tmp, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
            rename($tmp, $path);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function load(string $matchId): ?array
    {
        $path = $this->pathFor($matchId);
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException("Corrupt match record for $matchId");
        }

        $rosterA = new TeamRoster(
            TeamId::A,
            $data['rosters']['A']['players'],
            $data['rosters']['A']['liberos'] ?? [],
        );
        $rosterB = new TeamRoster(
            TeamId::B,
            $data['rosters']['B']['players'],
            $data['rosters']['B']['liberos'] ?? [],
        );
        $events = array_map(
            static fn (array $row) => MatchEvent::fromArray($row),
            $data['events'] ?? [],
        );

        return [$rosterA, $rosterB, $events];
    }

    private function pathFor(string $matchId): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $matchId)) {
            throw new \InvalidArgumentException('Invalid match id');
        }
        return $this->dataDir . DIRECTORY_SEPARATOR . $matchId . '.json';
    }
}
