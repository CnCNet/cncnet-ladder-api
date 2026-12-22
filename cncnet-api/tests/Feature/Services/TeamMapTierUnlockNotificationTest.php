<?php

namespace Tests\Feature\Services;

use App\Http\Services\TeamMapTierUnlockService;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerAlert;
use App\Models\TeamMapTierNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class TeamMapTierUnlockNotificationTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private Ladder $ladder;
    private LadderHistory $history;
    private TeamMapTierUnlockService $service;
    private int $counter = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ladder = $this->makeLadder(4, true);
        $this->ladder->update(['name' => 'RA2 2v2']);
        $this->ladder->qmLadderRules->update(['team_map_unlock_games' => 25]);
        // 4 pool maps: 3 in tier 1, 1 in tier 2
        foreach ($this->ladder->mapPool->maps()->orderBy('bit_idx')->get() as $i => $m)
        {
            DB::table('qm_maps')->where('id', $m->id)->update(['map_tier' => $i < 3 ? 1 : 2]);
        }
        $this->ladder->refresh();
        $this->history = $this->makeLadderHistory($this->ladder);
        $this->service = new TeamMapTierUnlockService();
    }

    private function recordGames(Player $p, int $n): void
    {
        for ($i = 0; $i < $n; $i++)
        {
            $gameId = DB::table('games')->insertGetId(['ladder_history_id' => $this->history->id]);
            $reportId = DB::table('game_reports')->insertGetId(['game_id' => $gameId, 'player_id' => $p->id, 'valid' => 1, 'best_report' => 1]);
            DB::table('player_game_reports')->insert(['game_id' => $gameId, 'game_report_id' => $reportId, 'player_id' => $p->id, 'spectator' => 0]);
        }
    }

    private function player(int $games = 0, ?User $user = null, ?Ladder $ladder = null): Player
    {
        $user ??= $this->makeUser('u' . (++$this->counter));
        $p = $this->makePlayerForLadder('p' . (++$this->counter), $ladder ?? $this->ladder, $user);
        $this->recordGames($p, $games);

        return $p;
    }

    private function notify(Player $p, bool $observer = false): void
    {
        $this->service->notifyOnQueueStart($this->ladder->fresh(), $p->fresh(), $observer);
    }

    public function test_locked_player_gets_one_alert_with_progress_and_tier_one_count(): void
    {
        $p = $this->player(3);

        $this->notify($p);
        $this->notify($p);

        $alerts = PlayerAlert::where('player_id', $p->id)->get();
        $this->assertCount(1, $alerts);
        $this->assertTrue((bool) $alerts[0]->automated);
        $this->assertStringContainsString('New to RA2 2v2?', $alerts[0]->message);
        $this->assertStringContainsString('3 Tier 1 maps', $alerts[0]->message);
        $this->assertStringContainsString('(3/25 so far)', $alerts[0]->message);
        $this->assertTrue($alerts[0]->expires_at > now()->addDays(29));
    }

    public function test_unlock_alert_follows_locked_alert_once(): void
    {
        $p = $this->player(24);
        $this->notify($p);
        $this->recordGames($p, 1);

        $this->notify($p);
        $this->notify($p);

        $messages = PlayerAlert::where('player_id', $p->id)->orderBy('id')->pluck('message');
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('all maps are now unlocked', $messages[1]);
        $this->assertStringContainsString('Team Ladder Map Pool', $messages[1]);
    }

    public function test_player_past_threshold_without_locked_alert_gets_nothing(): void
    {
        $p = $this->player(40);

        $this->notify($p);

        $this->assertSame(0, PlayerAlert::count());
        $notice = TeamMapTierNotice::first();
        $this->assertNotNull($notice->unlocked_at);
        $this->assertNull($notice->unlocked_alerted_at);
    }

    public function test_unlocked_account_needs_no_game_count_on_later_sessions(): void
    {
        $p = $this->player(40);
        $this->notify($p);
        $ladder = $this->ladder->fresh(['qmLadderRules']);
        $player = Player::with('user')->find($p->id);

        DB::enableQueryLog();
        $this->service->notifyOnQueueStart($ladder, $player);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('team_map_tier_notices', $queries[0]);
    }

    public function test_duplicate_account_does_not_get_the_alert_again(): void
    {
        $main = $this->player(3);
        $this->notify($main);
        $altUser = $this->makeUser('alt');
        $altUser->primary_user_id = $main->user_id;
        $altUser->save();
        $alt = $this->player(0, $altUser);

        $this->notify($alt);

        $this->assertSame(0, PlayerAlert::where('player_id', $alt->id)->count());
    }

    public function test_no_alert_or_query_when_threshold_is_zero(): void
    {
        $this->ladder->qmLadderRules->update(['team_map_unlock_games' => 0]);
        $p = $this->player(0);
        $ladder = $this->ladder->fresh(['qmLadderRules']);
        $player = Player::with('user')->find($p->id);

        DB::enableQueryLog();
        $this->service->notifyOnQueueStart($ladder, $player);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queries);
        $this->assertSame(0, PlayerAlert::count());
    }

    public function test_no_alert_on_one_v_one_or_clan_ladders(): void
    {
        $p = $this->player(0);

        $this->ladder->qmLadderRules->update(['player_count' => 2]);
        $this->notify($p);

        $this->ladder->qmLadderRules->update(['player_count' => 4]);
        $this->ladder->update(['clans_allowed' => true]);
        $this->notify($p);

        $this->assertSame(0, PlayerAlert::count());
        $this->assertSame(0, TeamMapTierNotice::count());
    }

    public function test_no_alert_for_observers(): void
    {
        $p = $this->player(0);

        $this->notify($p, true);

        $this->assertSame(0, PlayerAlert::count());
    }

    public function test_staff_accounts_playing_still_get_the_alert(): void
    {
        $mod = $this->makeUser('mod');
        $mod->group = User::Moderator;
        $mod->save();
        $p = $this->player(0, $mod);

        $this->notify($p);

        $this->assertSame(1, PlayerAlert::count());
    }

    public function test_errors_are_logged_and_not_thrown(): void
    {
        Log::spy();
        $p = $this->player(0);
        DB::statement('DROP TABLE team_map_tier_notices');

        $this->notify($p);

        Log::shouldHaveReceived('error')->withArgs(fn ($m) => str_contains($m, 'Team map tier alert failed'))->once();
    }
}
