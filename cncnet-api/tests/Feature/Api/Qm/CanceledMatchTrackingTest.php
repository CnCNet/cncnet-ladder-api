<?php

namespace Tests\Feature\Api\Qm;

use App\Http\Services\QmCanceledMatchService;
use App\Models\QmCanceledMatch;
use App\Models\QmMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class CanceledMatchTrackingTest extends TestCase
{
    use RefreshDatabase;
    use CanceledMatchFixtures;
    use JwtAuthHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStateTypes();
    }

    private function service(): QmCanceledMatchService
    {
        return app(QmCanceledMatchService::class);
    }

    private function classifyMatch(QmMatch $qmMatch): string
    {
        $qmMatch->load(['map.map', 'players.player']);
        $states = $this->service()->loadStates([$qmMatch->id])->get($qmMatch->id, collect());

        return $this->service()->classify($qmMatch, $states);
    }

    private function playerData(QmMatch $qmMatch): array
    {
        $qmMatch->load(['map.map', 'players.player']);
        $states = $this->service()->loadStates([$qmMatch->id])->get($qmMatch->id, collect());
        $usernames = $this->service()->loadUsernames($this->service()->recoveredPlayerIds($qmMatch, $states));

        return $this->service()->buildPlayerData($qmMatch, $states, $usernames);
    }

    private function detect(): void
    {
        $this->artisan('qm:detect-failed-launches')->assertSuccessful();
    }

    // ---- Schema and model ----

    public function test_reason_column_stores_new_detector_reasons(): void
    {
        [$m1] = $this->makeNoReportMatch(2, now()->subHour());
        [$m2] = $this->makeNoReportMatch(2, now()->subHour());

        $a = $this->cancelRow($m1, ['reason' => 'load_aborted']);
        $b = $this->cancelRow($m2, ['reason' => 'connection_failed']);

        $this->assertSame('load_aborted', $a->fresh()->reason);
        $this->assertSame('connection_failed', $b->fresh()->reason);
    }

    public function test_clear_detected_failures_removes_all_detector_reasons(): void
    {
        foreach (['load_aborted', 'connection_failed', 'failed_launch'] as $reason)
        {
            [$m] = $this->makeNoReportMatch(2, now()->subHour());
            $this->cancelRow($m, ['reason' => $reason]);

            QmCanceledMatch::clearDetectedFailures($m->id);

            $this->assertSame(0, QmCanceledMatch::where('qm_match_id', $m->id)->count());
        }
    }

    public function test_clear_detected_failures_keeps_player_canceled_rows(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subHour());
        $this->cancelRow($m, ['reason' => 'player_canceled']);

        QmCanceledMatch::clearDetectedFailures($m->id);

        $this->assertSame(1, QmCanceledMatch::where('qm_match_id', $m->id)->count());
    }

    public function test_state_label_maps_states_to_neutral_labels(): void
    {
        $this->assertSame('Ready', QmCanceledMatch::stateLabel(['last_state' => 'Ready']));
        $this->assertSame('Reached', QmCanceledMatch::stateLabel(['last_state' => 'Reached']));
        $this->assertSame('Not reached', QmCanceledMatch::stateLabel(['last_state' => 'NotReached']));
        $this->assertSame('Spawned', QmCanceledMatch::stateLabel(['last_state' => 'GameSpawned']));
        $this->assertSame('Exited after 21s', QmCanceledMatch::stateLabel(['last_state' => 'GameFinished', 'exited_after_seconds' => 21]));
        $this->assertSame('Exited', QmCanceledMatch::stateLabel(['last_state' => 'GameFinished', 'exited_after_seconds' => null]));
        $this->assertSame('Crashed', QmCanceledMatch::stateLabel(['last_state' => 'GameCrashed']));
        $this->assertSame('Canceled', QmCanceledMatch::stateLabel(['last_state' => 'NotReady']));
        $this->assertSame('No status', QmCanceledMatch::stateLabel(['last_state' => null]));
    }

    public function test_state_label_is_null_for_legacy_entries(): void
    {
        $this->assertNull(QmCanceledMatch::stateLabel(['username' => 'A', 'color' => 1]));
    }

    public function test_reason_badge_has_distinct_label_per_reason(): void
    {
        $badges = array_map(fn($r) => QmCanceledMatch::reasonBadge($r), ['player_canceled', 'connection_failed', 'load_aborted', 'failed_launch']);

        $this->assertSame(['Player Canceled', 'Connection Failed', 'Load Aborted', 'Failed Launch'], array_column($badges, 'label'));
        $this->assertCount(4, array_unique(array_column($badges, 'bg')));
    }

    // ---- Service: classification ----

    public function test_classifies_match_with_spawned_player_as_load_aborted(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach (['Ready', 'Reached', 'GameSpawned', 'GameFinished'] as $s) $this->addState($p[1], $m, $s, $t);
        foreach (['Ready', 'Reached'] as $s) $this->addState($p[2], $m, $s, $t);

        $this->assertSame('load_aborted', $this->classifyMatch($m));
    }

    public function test_spawn_takes_precedence_over_not_reached(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach (['Ready', 'NotReached', 'GameSpawned'] as $s) $this->addState($p[1], $m, $s, $t);

        $this->assertSame('load_aborted', $this->classifyMatch($m));
    }

    public function test_classifies_not_reached_as_connection_failed(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach (['Ready', 'NotReached'] as $s) $this->addState($p[1], $m, $s, $t);
        foreach (['Ready', 'Reached'] as $s) $this->addState($p[2], $m, $s, $t);

        $this->assertSame('connection_failed', $this->classifyMatch($m));
    }

    public function test_classifies_ready_without_reached_as_connection_failed(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        $this->addState($p[1], $m, 'Ready', $t);
        foreach (['Ready', 'Reached'] as $s) $this->addState($p[2], $m, $s, $t);

        $this->assertSame('connection_failed', $this->classifyMatch($m));
    }

    public function test_classifies_match_without_states_as_failed_launch(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));

        $this->assertSame('failed_launch', $this->classifyMatch($m));
    }

    public function test_classifies_all_reached_without_spawn_as_failed_launch(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach ([1, 2] as $i) foreach (['Ready', 'Reached'] as $s) $this->addState($p[$i], $m, $s, $t);

        $this->assertSame('failed_launch', $this->classifyMatch($m));
    }

    public function test_observer_states_are_ignored_for_classification(): void
    {
        [$m, $p] = $this->makeNoReportMatch(3, now()->subMinutes(30), [3 => ['is_observer' => true]]);
        $t = now()->subMinutes(29);
        foreach ([1, 2] as $i) foreach (['Ready', 'Reached'] as $s) $this->addState($p[$i], $m, $s, $t);
        foreach (['Ready', 'Reached', 'GameSpawned'] as $s) $this->addState($p[3], $m, $s, $t);

        $this->assertSame('failed_launch', $this->classifyMatch($m));
    }

    // ---- Service: player data ----

    public function test_player_data_includes_player_whose_match_player_row_was_deleted(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach ([1, 2, 3, 4] as $i) $this->addState($p[$i], $m, 'Ready', $t);
        $this->dropMatchPlayer($p[2], $m);

        $data = $this->playerData($m);

        $this->assertCount(4, $data);
        $this->assertSame($p[2]->id, $data[3]['player_id']);
        $this->assertNull($data[3]['color']);
        $this->assertSame($p[2]->username, $data[3]['username']);
    }

    public function test_player_data_excludes_known_observers(): void
    {
        [$m, $p] = $this->makeNoReportMatch(3, now()->subMinutes(30), [3 => ['is_observer' => true]]);
        $this->addState($p[3], $m, 'Ready', now()->subMinutes(29));

        $data = $this->playerData($m);

        $this->assertSame([$p[1]->id, $p[2]->id], array_column($data, 'player_id'));
    }

    public function test_player_data_uses_unknown_for_unresolvable_player(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->addState(999999, $m, 'Ready', now()->subMinutes(29));

        $row = $this->service()->recordDetectedFailure(
            $m->load(['map.map', 'players.player']),
            $this->service()->loadStates([$m->id])->get($m->id),
            []
        );

        $entry = collect($row->player_data)->firstWhere('player_id', 999999);
        $this->assertSame('Unknown', $entry['username']);
        $this->assertStringNotContainsString('Unknown', $row->affected_player_usernames);
        $this->assertStringNotContainsString('Unknown', (string) $row->canceled_by_usernames);
    }

    public function test_player_data_records_last_state_and_exit_timing(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = Carbon::now()->subMinutes(29)->startOfSecond();
        $this->addState($p[1], $m, 'Ready', $t->copy()->subSeconds(10));
        $this->addState($p[1], $m, 'GameSpawned', $t);
        $this->addState($p[1], $m, 'GameFinished', $t->copy()->addSeconds(21));
        $this->addState($p[2], $m, 'Ready', $t);
        $this->addState($p[2], $m, 'Reached', $t);

        $data = $this->playerData($m);

        $this->assertSame('GameFinished', $data[0]['last_state']);
        $this->assertSame(21, $data[0]['exited_after_seconds']);
        $this->assertNotNull($data[0]['spawned_at']);
        $this->assertNotNull($data[0]['finished_at']);
        $this->assertSame('Reached', $data[1]['last_state']);
        $this->assertNull($data[1]['spawned_at']);
        $this->assertNull($data[1]['finished_at']);
        $this->assertNull($data[1]['exited_after_seconds']);
    }

    public function test_spawned_player_without_finish_has_no_exit_time(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach (['Ready', 'Reached', 'GameSpawned'] as $s) $this->addState($p[1], $m, $s, $t);

        $data = $this->playerData($m);

        $this->assertSame('GameSpawned', $data[0]['last_state']);
        $this->assertNull($data[0]['finished_at']);
        $this->assertNull($data[0]['exited_after_seconds']);
    }

    // ---- Service: cancellations ----

    private function cancel(QmMatch $m, $player): QmCanceledMatch
    {
        return $this->service()->recordPlayerCancel($m, $player);
    }

    public function test_second_cancel_updates_existing_row(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(5));
        $created = $this->cancel($m, $p[1])->created_at;
        $this->cancel($m, $p[3]);

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('player_canceled', $row->reason);
        $this->assertSame($p[1]->username . ',' . $p[3]->username, $row->canceled_by_usernames);
        $this->assertSame($p[2]->username . ',' . $p[4]->username, $row->affected_player_usernames);
        $this->assertSame($p[1]->id, $row->player_id);
        $this->assertTrue($created->equalTo($row->created_at));
    }

    public function test_repeated_cancel_by_same_player_is_not_duplicated(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(5));
        $this->cancel($m, $p[1]);
        $this->cancel($m, $p[1]);

        $this->assertSame(1, QmCanceledMatch::where('qm_match_id', $m->id)->count());
        $this->assertSame($p[1]->username, QmCanceledMatch::first()->canceled_by_usernames);
    }

    public function test_cancel_converts_detector_row_to_player_canceled(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m, ['reason' => 'failed_launch']);

        $this->cancel($m, $p[1]);

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('player_canceled', $rows[0]->reason);
        $this->assertSame($p[1]->username, $rows[0]->canceled_by_usernames);
        $this->assertSame($p[1]->id, $rows[0]->player_id);
    }

    // ---- Endpoint ----

    private function postNotReady(QmMatch $m, $player): \Illuminate\Testing\TestResponse
    {
        return $this->jwtAuth($player->user)
            ->post('/api/v1/qm/' . $this->cancelLadder->abbreviation . '/' . $player->username, [
                'version' => '1.83',
                'type' => 'update',
                'status' => 'NotReady',
                'seed' => $m->seed,
            ]);
    }

    public function test_two_not_ready_updates_create_one_row_with_both_cancelers(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(5));

        $this->postNotReady($m, $p[1])->assertOk();
        $this->postNotReady($m, $p[3])->assertOk();

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('player_canceled', $rows[0]->reason);
        $this->assertSame($p[1]->username . ',' . $p[3]->username, $rows[0]->canceled_by_usernames);
    }

    public function test_not_ready_update_response_is_unchanged(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(5));

        $response = $this->postNotReady($m, $p[1]);

        $response->assertOk()->assertExactJson(['message' => 'update qm match: NotReady']);
        $this->assertDatabaseHas('qm_match_states', ['player_id' => $p[1]->id, 'qm_match_id' => $m->id, 'state_type_id' => 7]);
    }

    // ---- Detector ----

    public function test_detector_logs_load_aborted_match(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        $this->addState($p[1], $m, 'GameSpawned', $t);
        $this->addState($p[1], $m, 'GameFinished', $t->copy()->addSeconds(5));

        $this->detect();

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('load_aborted', $rows[0]->reason);
        $this->assertArrayHasKey('last_state', $rows[0]->player_data[0]);
    }

    public function test_detector_logs_connection_failed_match(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->addState($p[1], $m, 'NotReached', now()->subMinutes(29));

        $this->detect();

        $this->assertSame('connection_failed', QmCanceledMatch::where('qm_match_id', $m->id)->first()->reason);
    }

    public function test_detector_logs_failed_launch_without_states(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));

        $this->detect();

        $this->assertSame('failed_launch', QmCanceledMatch::where('qm_match_id', $m->id)->first()->reason);
    }

    public function test_detector_picks_up_three_hour_old_game(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subHours(3));

        $this->detect();

        $this->assertSame(1, QmCanceledMatch::where('qm_match_id', $m->id)->count());
    }

    public function test_detector_ignores_games_outside_window(): void
    {
        $this->makeNoReportMatch(2, now()->subHours(25));
        $this->makeNoReportMatch(2, now()->subMinutes(10));

        $this->detect();

        $this->assertSame(0, QmCanceledMatch::count());
    }

    public function test_detector_keeps_existing_player_canceled_row(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m, ['reason' => 'player_canceled']);
        $this->addState($p[1], $m, 'GameSpawned', now()->subMinutes(29));

        $this->detect();
        $this->detect();

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('player_canceled', $rows[0]->reason);
    }

    public function test_detector_lists_player_whose_match_player_row_was_deleted(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->addState($p[2], $m, 'Ready', now()->subMinutes(29));
        $this->dropMatchPlayer($p[2], $m);

        $this->detect();

        $row = QmCanceledMatch::where('qm_match_id', $m->id)->first();
        $this->assertCount(2, $row->player_data);
        $this->assertEqualsCanonicalizing([$p[1]->username, $p[2]->username], explode(',', $row->affected_player_usernames));
    }

    private function countDetectorQueries(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->detect();
        DB::disableQueryLog();

        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn($q) => str_starts_with(strtolower(ltrim($q)), 'select'));

        return [
            $queries->filter(fn($q) => str_contains($q, 'qm_match_states'))->count(),
            $queries->filter(fn($q) => preg_match('/(from|join)\s+`?players`?(\s|$)/i', $q))->count(),
        ];
    }

    public function test_detector_batches_state_and_player_queries(): void
    {
        [$m1, $p1] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->addState($p1[1], $m1, 'Ready', now()->subMinutes(29));
        $this->addState($p1[2], $m1, 'Ready', now()->subMinutes(29));
        $this->dropMatchPlayer($p1[2], $m1);

        $single = $this->countDetectorQueries();

        QmCanceledMatch::query()->delete();
        foreach ([1, 2, 3] as $_)
        {
            [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
            $this->addState($p[1], $m, 'Ready', now()->subMinutes(29));
            $this->addState($p[2], $m, 'Ready', now()->subMinutes(29));
            $this->dropMatchPlayer($p[2], $m);
        }

        $multiple = $this->countDetectorQueries();

        $this->assertSame(4, QmCanceledMatch::count());
        $this->assertSame($single, $multiple);
    }

    // ---- Page ----

    private function page(): \Illuminate\Testing\TestResponse
    {
        return $this->get('/canceledMatches/' . $this->cancelLadder->abbreviation);
    }

    public function test_canceled_matches_page_is_publicly_cached_for_one_minute(): void
    {
        $this->makeNoReportMatch(2, now()->subMinutes(30));

        $response = $this->page()->assertOk();

        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=60', $cacheControl);
    }

    public function test_page_shows_badge_for_each_reason(): void
    {
        foreach (['player_canceled', 'connection_failed', 'load_aborted', 'failed_launch'] as $reason)
        {
            [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
            $this->cancelRow($m, ['reason' => $reason, 'player_data' => [['username' => 'X' . $reason, 'color' => 1]]]);
        }

        $this->page()->assertOk()
            ->assertSee('Player Canceled')
            ->assertSee('Connection Failed')
            ->assertSee('Load Aborted')
            ->assertSee('Failed Launch');
    }

    public function test_page_shows_neutral_state_labels(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m, ['reason' => 'load_aborted', 'player_data' => [
            ['player_id' => 1, 'username' => 'AlphaPlayer', 'color' => 1, 'last_state' => 'GameFinished', 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => 21],
            ['player_id' => 2, 'username' => 'BetaPlayer', 'color' => null, 'last_state' => 'Reached', 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null],
        ]]);

        $response = $this->page()->assertOk()
            ->assertSee('Exited after 21s')
            ->assertSee('Reached');

        $content = strtolower($response->getContent());
        foreach (['culprit', 'suspect', 'blame'] as $word)
        {
            $this->assertStringNotContainsString($word, $content);
        }
    }

    public function test_page_shows_spawned_without_exit_time(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m, ['reason' => 'load_aborted', 'player_data' => [
            ['player_id' => 1, 'username' => 'AlphaPlayer', 'color' => 1, 'last_state' => 'GameSpawned', 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null],
        ]]);

        $this->page()->assertOk()->assertSee('(Spawned)', false)->assertDontSee('Exited');
    }

    public function test_page_renders_legacy_rows(): void
    {
        [$m1] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        [$m2] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m1, ['reason' => 'player_canceled', 'canceled_by_usernames' => 'LegacyA',
            'player_data' => [['username' => 'LegacyA', 'color' => 1], ['username' => 'LegacyB', 'color' => 2]]]);
        $this->cancelRow($m2, ['reason' => 'failed_launch', 'player_data' => [['username' => 'LegacyC', 'color' => 0]]]);

        $this->page()->assertOk()
            ->assertSeeInOrder(['LegacyA', '(canceled)'])
            ->assertSee('LegacyC')
            ->assertSee('Failed Launch');
    }
}
