<?php

declare(strict_types=1);

namespace Volley\Api;

use Volley\Engine\MatchEngine;
use Volley\Engine\SystemClock;
use Volley\Model\LineUp;
use Volley\Model\MatchEvent;
use Volley\Model\TeamId;
use Volley\Model\TeamRoster;
use Volley\Rules\RulesViolation;

/**
 * Request handler for the recording-desk API.
 *
 * The handler itself is stateless between requests: a match repository
 * (MatchRepository) owns persistence, so any PHP process can serve any
 * request. This is the natural shape for the PHP built-in server, FPM or
 * RoadRunner/FrankenPHP alike.
 */
final class MatchController
{
    public function __construct(
        private readonly MatchRepository $repository,
    ) {
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handle(string $method, string $path, ?array $body): array
    {
        try {
            return match (true) {
                $method === 'POST' && $path === '/matches' => $this->createMatch($body ?? []),
                $method === 'GET' && preg_match('#^/matches/([^/]+)$#', $path, $m) === 1
                    => $this->getMatch($m[1]),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/lineups$#', $path, $m) === 1
                    => $this->submitLineUp($m[1], $body ?? []),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/sets/start$#', $path, $m) === 1
                    => $this->startSet($m[1], $body ?? []),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/service-hits$#', $path, $m) === 1
                    => $this->serviceHit($m[1], $body ?? []),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/points$#', $path, $m) === 1
                    => $this->point($m[1], $body ?? []),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/substitutions$#', $path, $m) === 1
                    => $this->substitution($m[1], $body ?? []),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/libero-replacements$#', $path, $m) === 1
                    => $this->liberoReplacement($m[1], $body ?? []),
                $method === 'POST' && preg_match('#^/matches/([^/]+)/rotation-faults$#', $path, $m) === 1
                    => $this->rotationFault($m[1], $body ?? []),
                $method === 'GET' && preg_match('#^/matches/([^/]+)/events$#', $path, $m) === 1
                    => $this->events($m[1]),
                default => $this->error(404, 'NOT_FOUND', 'No route matches the request', ''),
            };
        } catch (RulesViolation $e) {
            return $this->error(422, $e->violationCode(), $e->getMessage(), $e->ruleRef, $e->context());
        } catch (\Throwable $e) {
            return $this->error(400, 'BAD_REQUEST', $e->getMessage(), '');
        }
    }

    private function createMatch(array $body): array
    {
        $matchId = $body['match_id'] ?? bin2hex(random_bytes(8));
        $rosterA = $this->rosterFromBody(TeamId::A, $body['team_a'] ?? []);
        $rosterB = $this->rosterFromBody(TeamId::B, $body['team_b'] ?? []);

        $engine = new MatchEngine($rosterA, $rosterB, new SystemClock());
        $this->repository->save($matchId, $rosterA, $rosterB, $engine->events());

        return ['status' => 201, 'body' => ['match_id' => $matchId, 'snapshot' => $engine->snapshot()->toArray()]];
    }

    private function getMatch(string $matchId): array
    {
        $engine = $this->load($matchId);
        return ['status' => 200, 'body' => ['match_id' => $matchId, 'snapshot' => $engine->snapshot()->toArray()]];
    }

    private function submitLineUp(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $team = $this->team($body, 'team');
        $playersByPosition = $this->intMap($body['players_by_position'] ?? null, 'players_by_position');
        $event = $engine->submitLineUp($team, $playersByPosition);
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => ['event' => $event->toArray()]];
    }

    private function startSet(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $firstServer = $this->team($body, 'first_server');
        $event = $engine->startSet($firstServer);
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => ['event' => $event->toArray(), 'snapshot' => $engine->snapshot()->toArray()]];
    }

    private function serviceHit(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $team = $this->team($body, 'team');
        $player = $this->int($body['player'] ?? null, 'player');
        $result = $engine->recordServiceHit($team, $player);
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => [
            'event_seq' => $result->eventSeq,
            'valid' => $result->valid,
            'expected_server' => $result->expectedServer,
            'violation' => $result->violationCode,
            'warning' => $result->valid ? null : 'Rotational fault recorded; sanction it with /rotation-faults once confirmed (Rule 7.7)',
        ]];
    }

    private function point(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $winner = $this->team($body, 'winner');
        $event = $engine->recordPoint($winner);
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => ['event' => $event->toArray(), 'snapshot' => $engine->snapshot()->toArray()]];
    }

    private function substitution(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $team = $this->team($body, 'team');
        if (isset($body['pairs']) && is_array($body['pairs'])) {
            $pairs = [];
            foreach ($body['pairs'] as $pair) {
                $pairs[] = [$this->int($pair[0] ?? null, 'outgoing'), $this->int($pair[1] ?? null, 'incoming')];
            }
            $events = $engine->substituteMany($team, $pairs, (bool) ($body['exceptional'] ?? false));
        } else {
            $events = [$engine->substitute(
                $team,
                $this->int($body['outgoing'] ?? null, 'outgoing'),
                $this->int($body['incoming'] ?? null, 'incoming'),
                (bool) ($body['exceptional'] ?? false),
            )];
        }
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => ['events' => array_map(static fn (MatchEvent $e) => $e->toArray(), $events)]];
    }

    private function liberoReplacement(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $team = $this->team($body, 'team');
        $event = $engine->liberoReplace(
            $team,
            $this->int($body['entering'] ?? null, 'entering'),
            $this->int($body['leaving'] ?? null, 'leaving'),
        );
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => ['event' => $event->toArray()]];
    }

    private function rotationFault(string $matchId, array $body): array
    {
        $engine = $this->load($matchId);
        $team = $this->team($body, 'team');
        $atServiceSeq = isset($body['service_event_seq']) ? $this->int($body['service_event_seq'], 'service_event_seq') : null;
        $report = $engine->sanctionRotationFault($team, $atServiceSeq);
        $this->persist($matchId, $engine);
        return ['status' => 201, 'body' => [
            'fault_event_seq' => $report->faultEventSeq,
            'fault_rally_index' => $report->faultRallyIndex,
            'points_cancelled' => $report->pointsCancelled,
            'cancelled_point_event_seqs' => $report->cancelledPointSeqs,
            'undone_event_seqs' => $report->undoneEventSeqs,
            'next_serving_team' => $report->nextServingTeam->value,
            'score_after' => $report->scoreAfter,
            'court_after' => $report->courtAfter,
            'snapshot' => $engine->snapshot()->toArray(),
        ]];
    }

    private function events(string $matchId): array
    {
        $engine = $this->load($matchId);
        return ['status' => 200, 'body' => [
            'match_id' => $matchId,
            'events' => array_map(static fn (MatchEvent $e) => $e->toArray(), $engine->events()),
        ]];
    }

    // ------------------------------------------------------------------

    private function load(string $matchId): MatchEngine
    {
        $record = $this->repository->load($matchId);
        if ($record === null) {
            throw new RulesViolation('NOT_FOUND', "Match $matchId does not exist", '');
        }
        [$rosterA, $rosterB, $events] = $record;
        return MatchEngine::replay($rosterA, $rosterB, $events, new SystemClock());
    }

    private function persist(string $matchId, MatchEngine $engine): void
    {
        $record = $this->repository->load($matchId);
        if ($record === null) {
            throw new RulesViolation('NOT_FOUND', "Match $matchId does not exist", '');
        }
        [$rosterA, $rosterB] = $record;
        $this->repository->save($matchId, $rosterA, $rosterB, $engine->events());
    }

    private function rosterFromBody(TeamId $team, mixed $data): TeamRoster
    {
        if (!is_array($data)) {
            throw new RulesViolation('BAD_REQUEST', "Missing roster for team {$team->value}", '4.1');
        }
        $players = $this->intList($data['players'] ?? null, 'players');
        $liberos = $this->intList($data['liberos'] ?? [], 'liberos');
        return new TeamRoster($team, $players, $liberos);
    }

    private function team(array $body, string $field): TeamId
    {
        $value = $body[$field] ?? null;
        if (!is_string($value) || TeamId::tryFrom($value) === null) {
            throw new RulesViolation('BAD_REQUEST', "Field '$field' must be 'A' or 'B'", '');
        }
        return TeamId::from($value);
    }

    private function int(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new RulesViolation('BAD_REQUEST', "Field '$field' must be an integer", '');
    }

    private function intList(mixed $value, string $field): array
    {
        if (!is_array($value) || $value === []) {
            throw new RulesViolation('BAD_REQUEST', "Field '$field' must be a non-empty array of integers", '');
        }
        return array_map(fn ($v) => $this->int($v, $field), array_values($value));
    }

    /**
     * @return array<int, int>
     */
    private function intMap(mixed $value, string $field): array
    {
        if (!is_array($value) || $value === []) {
            throw new RulesViolation('BAD_REQUEST', "Field '$field' must be an object mapping positions 1..6 to jersey numbers", '');
        }
        $map = [];
        foreach ($value as $position => $number) {
            $map[$this->int($position, 'position')] = $this->int($number, 'player');
        }
        return $map;
    }

    /**
     * @param array<string, scalar|null> $context
     * @return array{status: int, body: array<string, mixed>}
     */
    private function error(int $status, string $code, string $message, string $ruleRef, array $context = []): array
    {
        return ['status' => $status, 'body' => array_filter([
            'error' => $code,
            'message' => $message,
            'rule_ref' => $ruleRef !== '' ? $ruleRef : null,
            'context' => $context !== [] ? $context : null,
        ], static fn ($v) => $v !== null)];
    }
}
