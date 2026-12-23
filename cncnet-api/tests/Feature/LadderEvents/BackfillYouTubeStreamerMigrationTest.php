<?php

namespace Tests\Feature\LadderEvents;

use App\Models\Ladder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class BackfillYouTubeStreamerMigrationTest extends TestCase
{
    use RefreshDatabase;
    use EventFixtures;

    private const EMAIL = 'zharko_ra2@mail.ru';

    private function migration(): object
    {
        return require database_path('migrations/2026_12_01_000003_backfill_youtube_streamer_zharko.php');
    }

    private function makeZ(): User
    {
        $z = $this->makeUser('Zhasulan');
        DB::table('users')->where('id', $z->id)->update(['email' => self::EMAIL]);
        return $z->fresh();
    }

    private function addRow(User $user, string $createdAt, array $attrs = [], ?int $ladderId = null): int
    {
        $matchId = DB::table('qm_matches')->insertGetId([
            'ladder_id' => $ladderId ?? $this->ladder->id, 'qm_map_id' => 0, 'seed' => 1, 'tier' => 1,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        return DB::table('qm_match_players')->insertGetId(array_merge([
            'waiting' => false,
            'player_id' => $this->players[$user->id]->id,
            'ladder_id' => $ladderId ?? $this->ladder->id,
            'map_bitfield' => 0, 'chosen_side' => 0, 'actual_side' => 0, 'tier' => 1,
            'qm_match_id' => $matchId,
            'is_observer' => false,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ], $attrs));
    }

    private function marked(int $rowId): bool
    {
        return (bool) DB::table('qm_match_players')->where('id', $rowId)->value('youtube_live_at_start');
    }

    public function test_only_played_ra2_2v2_rows_since_the_event_start_are_marked(): void
    {
        $this->setUpEvent();
        $z = $this->makeZ();
        $otherLadder = Ladder::factory()->create(['abbreviation' => 'other', 'game' => 'yr', 'game_object_schema_id' => \App\Models\GameObjectSchema::factory()]);

        $before = $this->addRow($z, '2026-11-30 23:59:59');
        $atStart = $this->addRow($z, '2026-12-01 00:00:00', ['twitch_live_at_start' => true]);
        $later = $this->addRow($z, '2026-12-02 10:00:00');
        $observer = $this->addRow($z, '2026-12-02 11:00:00', ['is_observer' => true]);
        $elsewhere = $this->addRow($z, '2026-12-02 12:00:00', [], $otherLadder->id);

        $this->migration()->up();

        $this->assertFalse($this->marked($before));
        $this->assertTrue($this->marked($atStart));
        $this->assertTrue($this->marked($later));
        $this->assertFalse($this->marked($observer));
        $this->assertFalse($this->marked($elsewhere));
        $this->assertSame(1, (int) DB::table('qm_match_players')->where('id', $atStart)->value('twitch_live_at_start'));
        $this->assertSame(0, (int) DB::table('qm_match_players')->where('id', $later)->value('twitch_live_at_start'));
    }

    public function test_user_gets_flag_and_youtube_profile(): void
    {
        $this->setUpEvent();
        $z = $this->makeZ();
        $this->assertFalse((bool) $z->streams_on_youtube);

        $this->migration()->up();

        $z->refresh();
        $this->assertTrue($z->streams_on_youtube);
        $this->assertSame('@KirovReporting', $z->youtube_profile);
        $this->assertSame('https://youtube.com/@KirovReporting', $z->getYouTubeProfile());
    }

    public function test_running_twice_leaves_the_same_state(): void
    {
        $this->setUpEvent();
        $z = $this->makeZ();
        $row = $this->addRow($z, '2026-12-03 10:00:00');

        $this->migration()->up();
        $first = [DB::table('users')->where('id', $z->id)->first(), DB::table('qm_match_players')->where('id', $row)->first()];
        $this->migration()->up();
        $second = [DB::table('users')->where('id', $z->id)->first(), DB::table('qm_match_players')->where('id', $row)->first()];

        $this->assertEquals($first, $second);
        $this->assertTrue($this->marked($row));
    }

    public function test_missing_user_changes_nothing_and_logs_a_warning(): void
    {
        $this->setUpEvent();
        $other = $this->makeUser('Someone');
        $row = $this->addRow($other, '2026-12-03 10:00:00');
        Log::spy();

        $this->migration()->up();

        $this->assertFalse($this->marked($row));
        $this->assertFalse((bool) DB::table('users')->where('id', $other->id)->value('streams_on_youtube'));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_missing_ladder_sets_the_flag_only_and_logs_a_warning(): void
    {
        $this->setUpEvent();
        $z = $this->makeZ();
        $row = $this->addRow($z, '2026-12-03 10:00:00');
        DB::table('ladders')->where('id', $this->ladder->id)->update(['abbreviation' => 'renamed']);
        Log::spy();

        $this->migration()->up();

        $this->assertTrue((bool) DB::table('users')->where('id', $z->id)->value('streams_on_youtube'));
        $this->assertFalse($this->marked($row));
        Log::shouldHaveReceived('warning')->once();
    }
}
