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

    public function test_clear_detected_failures_removes_empty_reason_rows(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subHour());
        $row = $this->cancelRow($m);
        DB::table('qm_canceled_matches')->where('id', $row->id)->update(['reason' => '']);

        QmCanceledMatch::clearDetectedFailures($m->id);

        $this->assertSame(0, QmCanceledMatch::where('qm_match_id', $m->id)->count());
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

    public function test_reason_badge_for_empty_reason_is_not_player_canceled(): void
    {
        foreach (['', null, 'something_else'] as $reason)
        {
            $this->assertSame('Unknown', QmCanceledMatch::reasonBadge($reason)['label']);
        }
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

    // ---- Model: per-player labels ----

    private function pd(string $name, ?string $state, ?string $spawned = null, ?int $exited = null): array
    {
        return ['player_id' => 1, 'username' => $name, 'color' => 1, 'last_state' => $state, 'spawned_at' => $spawned, 'finished_at' => null, 'exited_after_seconds' => $exited];
    }

    public function test_player_labels_mark_only_cancelers_on_player_canceled_rows(): void
    {
        $data = [$this->pd('Rateater69', 'NotReached'), $this->pd('_', 'NotReady'), $this->pd('OckyTheWeak', 'NotReached'), $this->pd('NoCounter', 'NotReached')];
        $this->assertSame([null, 'canceled', null, null], QmCanceledMatch::playerLabels($data, 'player_canceled', '_'));

        $legacy = [['username' => 'A', 'color' => 1], ['username' => 'B', 'color' => 2]];
        $this->assertSame(['canceled', null], QmCanceledMatch::playerLabels($legacy, 'player_canceled', 'A'));
    }

    public function test_player_labels_mark_only_outliers_on_connection_failed_rows(): void
    {
        $data = [$this->pd('A', 'Reached'), $this->pd('B', 'Reached'), $this->pd('C', 'NotReached'), $this->pd('D', 'Reached')];
        $this->assertSame([null, null, 'Not reached', null], QmCanceledMatch::playerLabels($data, 'connection_failed', null));
    }

    public function test_player_labels_are_empty_when_all_connection_failed_states_match(): void
    {
        $data = [$this->pd('A', 'Ready'), $this->pd('B', 'Ready')];
        $this->assertSame([null, null], QmCanceledMatch::playerLabels($data, 'connection_failed', null));
    }

    public function test_player_labels_treat_missing_state_as_its_own_value(): void
    {
        $data = [$this->pd('A', 'Reached'), $this->pd('B', 'Reached'), $this->pd('C', 'Reached'), $this->pd('D', null)];
        $this->assertSame([null, null, null, 'No status'], QmCanceledMatch::playerLabels($data, 'connection_failed', null));
    }

    public function test_player_labels_on_connection_failed_tie(): void
    {
        $this->assertSame(['Not reached', 'Reached'], QmCanceledMatch::playerLabels(
            [$this->pd('A', 'NotReached'), $this->pd('B', 'Reached')], 'connection_failed', null));

        $this->assertSame(['Not reached', 'Not reached', 'Reached', 'Reached'], QmCanceledMatch::playerLabels(
            [$this->pd('A', 'NotReached'), $this->pd('B', 'NotReached'), $this->pd('C', 'Reached'), $this->pd('D', 'Reached')], 'connection_failed', null));

        $this->assertSame(['Not reached', 'Reached', null], QmCanceledMatch::playerLabels(
            [$this->pd('A', 'NotReached'), $this->pd('B', 'Reached'), ['username' => 'Legacy', 'color' => 1]], 'connection_failed', null));
    }

    public function test_player_labels_show_exit_time_and_spawned_on_load_aborted_rows(): void
    {
        $t = '2026-12-05T10:00:00+00:00';
        $data = [$this->pd('A', 'GameFinished', $t, 21), $this->pd('B', 'GameSpawned', $t), $this->pd('C', 'Reached'), $this->pd('D', 'GameFinished', $t, 0)];
        $this->assertSame(['exited 21s', 'spawned', null, 'exited 0s'], QmCanceledMatch::playerLabels($data, 'load_aborted', null));
    }

    public function test_player_labels_are_empty_on_failed_launch_and_unknown_reasons(): void
    {
        $data = [$this->pd('A', 'Reached'), $this->pd('B', 'Ready')];
        $this->assertSame([null, null], QmCanceledMatch::playerLabels($data, 'failed_launch', null));
        $this->assertSame([null, null], QmCanceledMatch::playerLabels($data, '', null));
    }

    // ---- Service: roster ----

    public function test_player_data_includes_roster_player_without_row_or_states(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(30));
        $this->setRoster($m, [$p[1], $p[2], $p[3], $p[4]]);
        $t = now()->subMinutes(29);
        foreach ([1, 2, 3] as $i) foreach (['Ready', 'Reached'] as $s) $this->addState($p[$i], $m, $s, $t);
        $this->dropMatchPlayer($p[4], $m);

        $data = $this->playerData($m->fresh());

        $this->assertSame([$p[1]->id, $p[2]->id, $p[3]->id, $p[4]->id], array_column($data, 'player_id'));
        $this->assertSame($p[4]->username, $data[3]['username']);
        $this->assertSame(4, $data[3]['color']);
        $this->assertNull($data[3]['last_state']);
    }

    public function test_detector_lists_roster_player_without_row_or_states(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(30));
        $this->setRoster($m, [$p[1], $p[2], $p[3], $p[4]]);
        $t = now()->subMinutes(29);
        foreach ([1, 2, 3] as $i) foreach (['Ready', 'Reached'] as $s) $this->addState($p[$i], $m, $s, $t);
        $this->dropMatchPlayer($p[4], $m);

        $this->detect();

        $row = QmCanceledMatch::where('qm_match_id', $m->id)->firstOrFail();
        $this->assertCount(4, $row->player_data);
        $this->assertEqualsCanonicalizing(
            array_map(fn($x) => $x->username, [$p[1], $p[2], $p[3], $p[4]]),
            explode(',', $row->affected_player_usernames)
        );
    }

    public function test_roster_observer_is_excluded_after_row_deletion(): void
    {
        [$m, $p] = $this->makeNoReportMatch(3, now()->subMinutes(30));
        $this->setRoster($m, [$p[1], $p[2]], [$p[3]]);
        $t = now()->subMinutes(29);
        foreach ([1, 2] as $i) foreach (['Ready', 'Reached'] as $s) $this->addState($p[$i], $m, $s, $t);
        $this->addState($p[3], $m, 'GameSpawned', $t);
        $this->dropMatchPlayer($p[3], $m);

        $m = $m->fresh();
        $this->assertNotContains($p[3]->id, array_column($this->playerData($m), 'player_id'));
        $this->assertSame('failed_launch', $this->classifyMatch($m));
    }

    public function test_state_only_player_follows_roster_players(): void
    {
        [$m, $p] = $this->makeNoReportMatch(3, now()->subMinutes(30));
        $this->setRoster($m, [$p[1], $p[2]]);
        $this->dropMatchPlayer($p[3], $m);
        $this->addState($p[3], $m, 'Ready', now()->subMinutes(29));

        $data = $this->playerData($m->fresh());

        $this->assertSame([$p[1]->id, $p[2]->id, $p[3]->id], array_column($data, 'player_id'));
        $this->assertNull($data[2]['color']);
    }

    public function test_null_roster_falls_back_to_current_participants(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(30));
        $t = now()->subMinutes(29);
        foreach ([1, 2, 3] as $i) $this->addState($p[$i], $m, 'Ready', $t);
        $this->dropMatchPlayer($p[4], $m);

        $this->assertCount(3, $this->playerData($m->fresh()));
    }

    /** A player that is in the states only, like an observer whose qm_match_players row was deleted. */
    private function stateOnlyPlayer(QmMatch $m): \App\Models\Player
    {
        $n = ++$this->fixtureCounter;

        return $this->makePlayerForLadder('Player' . $n, $this->cancelLadder, $this->makeUser('fixtureuser' . $n));
    }

    public function test_null_roster_quitter_without_open_slot_is_treated_as_observer(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $observer = $this->stateOnlyPlayer($m);
        $t = now()->subMinutes(29);
        foreach ([1, 2] as $i) $this->addState($p[$i], $m, 'Ready', $t);
        $this->addState($observer, $m, 'GameSpawned', $t);
        $this->addState($observer, $m, 'GameFinished', $t->copy()->addSeconds(5));

        $this->assertNotSame('load_aborted', $this->classifyMatch($m->fresh()));
        $this->assertSame([$p[1]->id, $p[2]->id], array_column($this->playerData($m->fresh()), 'player_id'));
    }

    public function test_null_roster_quitters_exceeding_open_slots_are_all_dropped(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $observer = $this->stateOnlyPlayer($m);
        $t = now()->subMinutes(29);
        $this->addState($p[1], $m, 'Ready', $t);
        $this->addState($p[2], $m, 'Ready', $t);
        $this->addState($observer, $m, 'GameSpawned', $t);
        $this->dropMatchPlayer($p[2], $m);

        $this->assertSame([$p[1]->id], array_column($this->playerData($m->fresh()), 'player_id'));
        $this->assertNotSame('load_aborted', $this->classifyMatch($m->fresh()));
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
        $this->dropMatchPlayer($p[2], $m); // open slot, so the state-only player counts as a player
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

    public function test_cancel_merges_duplicate_rows_and_keeps_earlier_cancelers(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $first = $this->cancelRow($m, ['reason' => 'failed_launch']);
        $this->cancelRow($m, ['reason' => 'player_canceled', 'player_id' => $p[1]->id, 'canceled_by_usernames' => $p[1]->username]);

        $this->cancel($m, $p[2]);

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($first->id, $rows[0]->id);
        $this->assertSame('player_canceled', $rows[0]->reason);
        $this->assertSame($p[1]->username . ',' . $p[2]->username, $rows[0]->canceled_by_usernames);
        $this->assertSame($p[1]->id, $rows[0]->player_id);
    }

    public function test_detector_skips_already_logged_matches(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->addState($p[1], $m, 'GameSpawned', now()->subMinutes(29));
        $row = $this->cancelRow($m, ['reason' => 'player_canceled', 'canceled_by_usernames' => $p[2]->username]);

        $this->detect();

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($row->id, $rows[0]->id);
        $this->assertSame('player_canceled', $rows[0]->reason);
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
        $this->setRoster($m1, [$p1[1], $p1[2]]);
        $this->dropMatchPlayer($p1[2], $m1);

        $single = $this->countDetectorQueries();

        QmCanceledMatch::query()->delete();
        foreach ([1, 2, 3] as $_)
        {
            [$m, $p] = $this->makeNoReportMatch(2, now()->subMinutes(30));
            $this->addState($p[1], $m, 'Ready', now()->subMinutes(29));
            $this->addState($p[2], $m, 'Ready', now()->subMinutes(29));
            $this->setRoster($m, [$p[1], $p[2]]);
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

    public function test_page_labels_only_cancelers_on_player_canceled_rows(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $entry = fn($n, $state) => ['player_id' => 1, 'username' => $n, 'color' => 1, 'last_state' => $state, 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null];
        $this->cancelRow($m, ['reason' => 'player_canceled', 'canceled_by_usernames' => '_', 'player_data' => [
            $entry('Rateater69', 'NotReached'), $entry('_', 'NotReady'), $entry('OckyTheWeak', 'NotReached'), $entry('NoCounter', 'NotReached'),
        ]]);

        $this->page()->assertOk()
            ->assertSeeInOrder(['Rateater69', '_', '(canceled)', 'OckyTheWeak', 'NoCounter'])
            ->assertDontSee('Not reached')
            ->assertDontSee('(Canceled)', false);
    }

    public function test_page_labels_only_differing_states_on_connection_failed_rows(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $entry = fn($n, $state) => ['player_id' => 1, 'username' => $n, 'color' => 1, 'last_state' => $state, 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null];
        $this->cancelRow($m, ['reason' => 'connection_failed', 'player_data' => [
            $entry('PA', 'Reached'), $entry('PB', 'Reached'), $entry('PC', 'Reached'), $entry('PD', 'NotReached'),
        ]]);

        $this->page()->assertOk()
            ->assertSee('(Not reached)', false)
            ->assertDontSee('(Reached)', false);
    }

    public function test_page_shows_exit_time_and_spawned_on_load_aborted_rows(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m, ['reason' => 'load_aborted', 'player_data' => [
            ['player_id' => 1, 'username' => 'AlphaPlayer', 'color' => 1, 'last_state' => 'GameFinished', 'spawned_at' => '2026-12-05T10:00:00+00:00', 'finished_at' => '2026-12-05T10:00:21+00:00', 'exited_after_seconds' => 21],
            ['player_id' => 2, 'username' => 'BetaPlayer', 'color' => 2, 'last_state' => 'GameSpawned', 'spawned_at' => '2026-12-05T10:00:00+00:00', 'finished_at' => null, 'exited_after_seconds' => null],
            ['player_id' => 3, 'username' => 'GammaPlayer', 'color' => 3, 'last_state' => 'Reached', 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null],
        ]]);

        $response = $this->page()->assertOk()
            ->assertSee('(exited 21s)', false)
            ->assertSee('(spawned)', false)
            ->assertDontSee('(Reached)', false)
            ->assertDontSee('Exited after');

        $content = strtolower($response->getContent());
        foreach (['culprit', 'suspect', 'blame'] as $word)
        {
            $this->assertStringNotContainsString($word, $content);
        }
    }

    public function test_page_shows_no_labels_on_failed_launch_rows(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subMinutes(30));
        $this->cancelRow($m, ['reason' => 'failed_launch', 'player_data' => [
            ['player_id' => 1, 'username' => 'AlphaPlayer', 'color' => 1, 'last_state' => 'Reached', 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null],
            ['player_id' => 2, 'username' => 'BetaPlayer', 'color' => 2, 'last_state' => 'Ready', 'spawned_at' => null, 'finished_at' => null, 'exited_after_seconds' => null],
        ]]);

        $this->page()->assertOk()
            ->assertDontSee('(Reached)', false)
            ->assertDontSee('(Ready)', false);
    }

    public function test_page_shows_no_status_for_roster_player_without_states_on_connection_failed_page(): void
    {
        [$m, $p] = $this->makeNoReportMatch(4, now()->subMinutes(30));
        $this->setRoster($m, [$p[1], $p[2], $p[3], $p[4]]);
        $t = now()->subMinutes(29);
        foreach ([1, 2, 3] as $i) $this->addState($p[$i], $m, 'NotReached', $t);
        $this->dropMatchPlayer($p[4], $m);

        $this->detect();

        $this->page()->assertOk()
            ->assertSeeInOrder([$p[3]->username, $p[4]->username, '(No status)'])
            ->assertSee('Connection Failed');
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
