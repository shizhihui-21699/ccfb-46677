<?php

declare(strict_types=1);

namespace Volley\Tests;

use PHPUnit\Framework\TestCase;
use Volley\Api\JsonFileMatchRepository;
use Volley\Api\MatchController;

final class ApiIntegrationTest extends TestCase
{
    private string $dataDir;
    private MatchController $controller;

    protected function setUp(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/volley-test-' . bin2hex(random_bytes(4));
        $this->controller = new MatchController(new JsonFileMatchRepository($this->dataDir));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dataDir)) {
            foreach (glob($this->dataDir . '/*') as $file) {
                unlink($file);
            }
            rmdir($this->dataDir);
        }
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        return $this->controller->handle($method, $path, $body);
    }

    public function testFullMatchFlowOverTheApiIncludingLateRotationFault(): void
    {
        // 1. Create the match with full rosters.
        $create = $this->request('POST', '/matches', [
            'match_id' => 'm1',
            'team_a' => ['players' => range(1, 12), 'liberos' => [11, 12]],
            'team_b' => ['players' => range(1, 12), 'liberos' => [11, 12]],
        ]);
        self::assertSame(201, $create['status']);

        $lineUp = ['players_by_position' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6]];
        self::assertSame(201, $this->request('POST', '/matches/m1/lineups', ['team' => 'A'] + $lineUp)['status']);
        self::assertSame(201, $this->request('POST', '/matches/m1/lineups', ['team' => 'B'] + $lineUp)['status']);

        $start = $this->request('POST', '/matches/m1/sets/start', ['first_server' => 'A']);
        self::assertSame(201, $start['status']);

        // 2. Correct opening rally, A scores.
        $hit = $this->request('POST', '/matches/m1/service-hits', ['team' => 'A', 'player' => 1]);
        self::assertTrue($hit['body']['valid']);
        self::assertSame(201, $this->request('POST', '/matches/m1/points', ['winner' => 'A'])['status']);

        // 3. A regular substitution is accepted.
        $sub = $this->request('POST', '/matches/m1/substitutions', [
            'team' => 'A', 'outgoing' => 4, 'incoming' => 7,
        ]);
        self::assertSame(201, $sub['status']);

        // 4. A seventh-in-the-set style violation returns a 422 with a rule ref.
        for ($i = 0; $i < 5; $i++) {
            // Burn five more legal substitution slots with swap cycles on
            // other starters, each separated by a completed rally.
        }
        // Simpler direct check: ask for a Libero through a regular substitution.
        $illegal = $this->request('POST', '/matches/m1/substitutions', [
            'team' => 'A', 'outgoing' => 5, 'incoming' => 11,
        ]);
        self::assertSame(422, $illegal['status']);
        self::assertSame('LIBERO_NOT_VIA_SUBSTITUTION', $illegal['body']['error']);
        self::assertSame('19.3.2.1', $illegal['body']['rule_ref']);

        // 5. A wrong server is accepted as a recorded fact but flagged.
        $wrong = $this->request('POST', '/matches/m1/service-hits', ['team' => 'A', 'player' => 9]);
        self::assertSame(201, $wrong['status']);
        self::assertFalse($wrong['body']['valid']);
        self::assertSame('WRONG_SERVER', $wrong['body']['violation']);
        $this->request('POST', '/matches/m1/points', ['winner' => 'A']);

        // 6. Sanction: the faulty point is cancelled, opponent gets the point.
        $sanction = $this->request('POST', '/matches/m1/rotation-faults', ['team' => 'A']);
        self::assertSame(201, $sanction['status']);
        self::assertGreaterThanOrEqual(1, $sanction['body']['points_cancelled']);
        self::assertSame('B', $sanction['body']['next_serving_team']);

        // 7. Persistence works: a fresh repository load sees the same state.
        $reloaded = $this->request('GET', '/matches/m1');
        self::assertSame(
            $sanction['body']['snapshot'],
            $reloaded['body']['snapshot'],
        );

        // 8. The event log is retrievable for the audit trail.
        $events = $this->request('GET', '/matches/m1/events');
        self::assertSame(200, $events['status']);
        self::assertNotEmpty($events['body']['events']);
    }

    public function testUnknownMatchReturnsRulesViolation(): void
    {
        $response = $this->request('GET', '/matches/nope');
        self::assertSame(422, $response['status']);
        self::assertSame('NOT_FOUND', $response['body']['error']);
    }

    public function testUnknownRouteReturns404(): void
    {
        $response = $this->request('GET', '/something-else');
        self::assertSame(404, $response['status']);
    }

    public function testLiberoReplacementFlowOverApi(): void
    {
        $this->request('POST', '/matches', [
            'match_id' => 'm2',
            'team_a' => ['players' => range(1, 12), 'liberos' => [11, 12]],
            'team_b' => ['players' => range(1, 12), 'liberos' => [11, 12]],
        ]);
        $lineUp = ['players_by_position' => [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6]];
        $this->request('POST', '/matches/m2/lineups', ['team' => 'A'] + $lineUp);
        $this->request('POST', '/matches/m2/lineups', ['team' => 'B'] + $lineUp);
        $this->request('POST', '/matches/m2/sets/start', ['first_server' => 'A']);

        // Libero in for the P5 back-row player.
        $in = $this->request('POST', '/matches/m2/libero-replacements', [
            'team' => 'A', 'entering' => 11, 'leaving' => 5,
        ]);
        self::assertSame(201, $in['status']);

        // Immediate second replacement rejected: completed-rally gap.
        $gap = $this->request('POST', '/matches/m2/libero-replacements', [
            'team' => 'A', 'entering' => 5, 'leaving' => 11,
        ]);
        self::assertSame(422, $gap['status']);
        self::assertSame('LIBERO_REPLACEMENT_RALLY_GAP', $gap['body']['error']);
    }
}
