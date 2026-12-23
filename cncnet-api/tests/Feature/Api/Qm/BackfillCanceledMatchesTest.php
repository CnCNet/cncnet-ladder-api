<?php

namespace Tests\Feature\Api\Qm;

use App\Models\QmCanceledMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackfillCanceledMatchesTest extends TestCase
{
    use RefreshDatabase;
    use CanceledMatchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStateTypes();
    }

    private function backfill(array $options = [])
    {
        return $this->artisan('qm:backfill-canceled-matches', $options);
    }

    public function test_backfill_reclassifies_failed_launch_rows(): void
    {
        $t = now()->subDay();
        [$m1, $p1] = $this->makeNoReportMatch(2, $t);
        [$m2, $p2] = $this->makeNoReportMatch(2, $t);
        [$m3] = $this->makeNoReportMatch(2, $t);
        $this->addState($p1[1], $m1, 'GameSpawned', $t);
        $this->addState($p2[1], $m2, 'NotReached', $t);
        $rows = [];
        foreach ([$m1, $m2, $m3] as $m)
        {
            $rows[] = $this->cancelRow($m, ['created_at' => $t, 'player_data' => [['username' => 'legacy', 'color' => 1]]]);
        }

        $this->backfill()->assertSuccessful();

        $this->assertSame('load_aborted', $rows[0]->fresh()->reason);
        $this->assertSame('connection_failed', $rows[1]->fresh()->reason);
        $this->assertSame('failed_launch', $rows[2]->fresh()->reason);
        foreach ($rows as $row)
        {
            $this->assertArrayHasKey('last_state', $row->fresh()->player_data[0]);
        }
    }

    public function test_backfill_reclassifies_empty_reason_rows(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->addState($p[1], $m, 'GameSpawned', $t);
        $row = $this->cancelRow($m, ['created_at' => $t]);
        DB::table('qm_canceled_matches')->where('id', $row->id)->update(['reason' => '']);

        $this->backfill()->assertSuccessful();

        $this->assertSame('load_aborted', $row->fresh()->reason);
    }

    public function test_backfill_restores_player_whose_match_player_row_was_deleted(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->addState($p[2], $m, 'Ready', $t);
        $this->dropMatchPlayer($p[2], $m);
        $row = $this->cancelRow($m, ['created_at' => $t, 'player_data' => [['username' => $p[1]->username, 'color' => 1]]]);

        $this->backfill()->assertSuccessful();

        $this->assertCount(2, $row->fresh()->player_data);
    }

    public function test_backfill_adds_roster_players(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->setRoster($m, [$p[1], $p[2]]);
        $this->dropMatchPlayer($p[2], $m);
        $row = $this->cancelRow($m, ['created_at' => $t, 'player_data' => [['username' => $p[1]->username, 'color' => 1]]]);

        $this->backfill()->assertSuccessful();

        $data = $row->fresh()->player_data;
        $this->assertCount(2, $data);
        $this->assertSame($p[2]->username, $data[1]['username']);
        $this->assertNull($data[1]['last_state']);
    }

    public function test_backfill_keeps_player_data_when_nothing_can_be_rebuilt(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->dropMatchPlayer($p[1], $m);
        $this->dropMatchPlayer($p[2], $m);
        $existing = [['username' => 'Kept', 'color' => 3]];
        $row = $this->cancelRow($m, ['created_at' => $t, 'player_data' => $existing]);

        $this->backfill()->assertSuccessful();

        $this->assertSame($existing, $row->fresh()->player_data);
    }

    public function test_backfill_merges_duplicate_rows(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $a = $this->cancelRow($m, ['created_at' => $t, 'reason' => 'player_canceled', 'player_id' => $p[1]->id, 'canceled_by_usernames' => $p[1]->username]);
        $c = $this->cancelRow($m, ['created_at' => $t, 'reason' => 'player_canceled', 'player_id' => $p[2]->id, 'canceled_by_usernames' => $p[2]->username]);
        $f = $this->cancelRow($m, ['created_at' => $t, 'reason' => 'failed_launch']);

        $this->backfill()->assertSuccessful();

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($a->id, $rows[0]->id);
        $this->assertSame('player_canceled', $rows[0]->reason);
        $this->assertSame($p[1]->username . ',' . $p[2]->username, $rows[0]->canceled_by_usernames);
        $this->assertSame($p[1]->id, $rows[0]->player_id);
    }

    public function test_backfill_skips_rows_older_than_window(): void
    {
        $t = now()->subDays(40);
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->addState($p[1], $m, 'GameSpawned', $t);
        $row = $this->cancelRow($m, ['created_at' => $t, 'player_data' => [['username' => 'old', 'color' => 1]]]);

        $this->backfill()->assertSuccessful();

        $fresh = $row->fresh();
        $this->assertSame('failed_launch', $fresh->reason);
        $this->assertSame([['username' => 'old', 'color' => 1]], $fresh->player_data);
    }

    public function test_backfill_dry_run_writes_nothing(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->addState($p[1], $m, 'GameSpawned', $t);
        $a = $this->cancelRow($m, ['created_at' => $t]);
        $b = $this->cancelRow($m, ['created_at' => $t]);

        $this->backfill(['--dry-run' => true])
            ->expectsOutputToContain('would merge 1')
            ->assertSuccessful();

        $this->assertSame(2, QmCanceledMatch::where('qm_match_id', $m->id)->count());
        $this->assertSame('failed_launch', $a->fresh()->reason);
    }

    public function test_backfill_is_idempotent(): void
    {
        $t = now()->subDay();
        [$m, $p] = $this->makeNoReportMatch(2, $t);
        $this->addState($p[1], $m, 'GameSpawned', $t);
        $this->addState($p[1], $m, 'GameFinished', $t->copy()->addSeconds(4));
        $this->cancelRow($m, ['created_at' => $t, 'updated_at' => $t]);
        $this->cancelRow($m, ['created_at' => $t, 'updated_at' => $t, 'reason' => 'player_canceled', 'canceled_by_usernames' => $p[1]->username]);

        $this->backfill()->expectsOutputToContain('merged 1')->assertSuccessful();
        $before = QmCanceledMatch::all()->map(fn($r) => [$r->id, (string) $r->updated_at]);

        $this->backfill()
            ->expectsOutputToContain('merged 0 matches (deleted 0 rows), reclassified 0, rebuilt 0')
            ->assertSuccessful();

        $after = QmCanceledMatch::all()->map(fn($r) => [$r->id, (string) $r->updated_at]);
        $this->assertEquals($before, $after);
    }

    public function test_backfill_merges_duplicates_that_straddle_the_window(): void
    {
        [$m, $p] = $this->makeNoReportMatch(2, now()->subDays(32));
        $old = $this->cancelRow($m, ['created_at' => now()->subDays(32), 'reason' => 'player_canceled', 'canceled_by_usernames' => $p[1]->username]);
        $this->cancelRow($m, ['created_at' => now()->subDays(30)]);
        $this->cancelRow($m, ['created_at' => now()->subDays(29)]);

        $this->backfill()->expectsOutputToContain('merged 1 matches (deleted 2 rows)')->assertSuccessful();

        $rows = QmCanceledMatch::where('qm_match_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($old->id, $rows[0]->id);
        $this->assertSame('player_canceled', $rows[0]->reason);
        $this->assertSame($p[1]->username, $rows[0]->canceled_by_usernames);
    }

    public function test_backfill_ignores_duplicates_entirely_outside_the_window(): void
    {
        [$m] = $this->makeNoReportMatch(2, now()->subDays(40));
        $this->cancelRow($m, ['created_at' => now()->subDays(40)]);
        $this->cancelRow($m, ['created_at' => now()->subDays(39)]);

        $this->backfill()->expectsOutputToContain('merged 0 matches')->assertSuccessful();

        $this->assertSame(2, QmCanceledMatch::where('qm_match_id', $m->id)->count());
    }
}
