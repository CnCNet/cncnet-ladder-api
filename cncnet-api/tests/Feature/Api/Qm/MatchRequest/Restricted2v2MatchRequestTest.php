<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerAlert;
use App\Models\QmLadderRules;
use App\Models\QmMatch;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Models\UserSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

/**
 * QM requests on a ranked 2v2 ladder which has a restricted ELO range.
 */
class Restricted2v2MatchRequestTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private const ALERT = 'Your ranked 2v2 matchmaking is limited';

    private Ladder $ladder;
    private LadderHistory $history;
    private Carbon $date;

    protected function setUp(): void
    {
        parent::setUp();

        $this->date = Carbon::create(2024, 4, 20, 10, 10, 0);
        Carbon::setTestNow($this->date);
        config(['cache.default' => 'array']);

        $this->ladder = $this->makeLadder(4, true);
        $this->ladder->ladder_type = Ladder::TWO_VS_TWO;
        $this->ladder->save();
        QmLadderRules::where('ladder_id', $this->ladder->id)->update(['restricted_elo_range' => 200, 'tier2_rating' => 0]);
        $this->history = $this->makeLadderHistory($this->ladder);
    }

    private function join(string $name, bool $restricted = false): Player
    {
        $user = $this->makeUser($name);
        if ($restricted)
        {
            UserSettings::where('user_id', $user->id)->update(['unrestricted_2v2' => false]);
        }
        $player = $this->makePlayerForLadder($name, $this->ladder, $user);
        $this->makePlayerHistory($player, $this->history);

        return $player;
    }

    private function request(Player $player, string $type = 'match me up', array $mapSides = [1, 1, 1, 1])
    {
        return $this->jwtAuth(User::find($player->user_id))->post('/api/v1/qm/tl/' . $player->username, [
            'version' => '1.83',
            'type' => $type,
            'map_bitfield' => 234325324,
            'side' => 1,
            'map_sides' => $mapSides,
        ]);
    }

    public function test_flagged_player_can_queue_when_range_is_set(): void
    {
        $player = $this->join('rookie', true);

        $this->request($player)->assertJson(['type' => 'please wait']);

        $this->assertSame(1, QmQueueEntry::count());
    }

    public function test_player_without_settings_row_can_queue_on_2v2_ladder(): void
    {
        QmLadderRules::where('ladder_id', $this->ladder->id)->update(['restricted_elo_range' => 0]);
        $player = $this->join('nosettings');
        UserSettings::where('user_id', $player->user_id)->delete();

        $response = $this->request($player)->assertJson(['type' => 'please wait']);

        $this->assertNull($response->json('warning'));
    }

    public function test_alert_is_sent_on_queue_join_but_not_on_later_polls(): void
    {
        $player = $this->join('rookie', true);

        $first = $this->request($player);
        $second = $this->request($player);

        $this->assertStringContainsString(self::ALERT, $first->json('warning'));
        $this->assertNull($second->json('warning'));
    }

    public function test_alert_is_not_repeated_on_rejoin_until_30_days_have_passed(): void
    {
        $player = $this->join('rookie', true);

        $this->request($player);
        $this->request($player, 'quit')->assertJson(['type' => 'quit']);

        $this->assertNull($this->request($player)->json('warning'));
        $this->request($player, 'quit')->assertJson(['type' => 'quit']);

        // Same month, so only the alert's cache entry has expired.
        $key = "restricted-2v2-alert:{$this->ladder->id}:{$player->user_id}";
        $this->assertTrue(Cache::has($key));
        Carbon::setTestNow($this->date->clone()->addDays(30)->addSecond());
        $this->assertFalse(Cache::has($key));
    }

    public function test_alert_is_added_after_existing_player_alert(): void
    {
        $player = $this->join('rookie', true);
        $alert = new PlayerAlert();
        $alert->player_id = $player->id;
        $alert->message = 'Please read the rules';
        $alert->expires_at = now()->addDay();
        $alert->save();

        $warning = $this->request($player)->json('warning');

        $this->assertStringContainsString('Please read the rules', $warning);
        $this->assertStringContainsString(self::ALERT, $warning);
        $this->assertLessThan(strpos($warning, self::ALERT), strpos($warning, 'Please read the rules'));
    }

    public function test_unflagged_player_gets_no_alert(): void
    {
        $player = $this->join('veteran');

        $response = $this->request($player)->assertJson(['type' => 'please wait']);

        $this->assertNull($response->json('warning'));
    }

    public function test_observe_only_restricted_player_gets_no_alert(): void
    {
        $player = $this->join('watcher', true);
        User::where('id', $player->user_id)->update(['group' => User::Admin]);
        UserSettings::where('user_id', $player->user_id)->update(['observer_mode' => UserSettings::OBSERVER_MODE_OBSERVE_ONLY]);

        $response = $this->request($player)->assertJson(['type' => 'please wait']);

        $this->assertNull($response->json('warning'));
        $this->assertTrue((bool) QmQueueEntry::first()->qmPlayer->isObserver());
    }

    private function rate(Player $player, int $rating): void
    {
        DB::table('user_ratings')->insert([
            'user_id' => $player->user_id,
            'ladder_id' => $this->ladder->id,
            'rating' => $rating,
            'deviation' => 350,
            'elo_rank' => 0,
            'alltime_rank' => 0,
            'rated_games' => 10,
            'active' => true,
        ]);
    }

    /** The restricted player is rated 1100; the others are unflagged with the given ratings. */
    private function makeGroup(int ...$ratings): array
    {
        $players = [$this->join('rookie', true)];
        $this->rate($players[0], 1100);

        foreach ($ratings as $i => $rating)
        {
            $player = $this->join('other' . $i);
            $this->rate($player, $rating);
            $players[] = $player;
        }

        return $players;
    }

    /** Everyone joins the queue, then polls again after a short wait. */
    private function pollTwice(array $players, array $mapSides = [1, 1, 1, 1]): array
    {
        foreach ($players as $player)
        {
            $this->request($player, 'match me up', $mapSides);
        }

        Carbon::setTestNow($this->date->clone()->addSeconds(8));

        return array_map(fn (Player $player) => $this->request($player, 'match me up', $mapSides)->json('type'), $players);
    }

    public function test_restricted_player_is_matched_within_range(): void
    {
        $types = $this->pollTwice($this->makeGroup(1250, 1280, 1290));

        $this->assertSame(['spawn', 'spawn', 'spawn', 'spawn'], $types);
    }

    public function test_nobody_is_matched_when_only_group_is_out_of_range(): void
    {
        $types = $this->pollTwice($this->makeGroup(1500, 1500, 1500));

        $this->assertSame(array_fill(0, 4, 'please wait'), $types);
        $this->assertSame(4, QmQueueEntry::count());
        $this->assertSame(0, QmMatch::count());
    }

    public function test_out_of_range_restricted_player_does_not_block_other_players(): void
    {
        $players = $this->makeGroup(1500, 1500, 1500, 1500);

        $types = $this->pollTwice($players);

        $this->assertSame(['please wait', 'spawn', 'spawn', 'spawn', 'spawn'], $types);
        $this->assertSame(1, QmQueueEntry::count());
        $this->assertSame($players[0]->id, QmQueueEntry::first()->qmPlayer->player_id);
    }

    public function test_observer_outside_range_joins_restricted_match(): void
    {
        $players = $this->makeGroup(1250, 1280, 1290);
        $observer = $this->join('watcher');
        $this->rate($observer, 1900);
        User::where('id', $observer->user_id)->update(['group' => User::Admin]);
        UserSettings::where('user_id', $observer->user_id)->update(['observer_mode' => UserSettings::OBSERVER_MODE_OBSERVE_ONLY]);

        // The observer queues first so they are waiting when the match forms.
        $this->pollTwice([$observer, ...$players]);

        $match = QmMatch::first();
        $this->assertNotNull($match);
        $this->assertSame(5, $match->players()->count());
        $this->assertTrue($match->players()->where('player_id', $observer->id)->where('is_observer', true)->exists());
    }

    /** Turns on the map tier lock. The pool's maps become tier 1, 1, 3 and 3, in veto order. */
    private function lockMapTiers(): void
    {
        QmLadderRules::where('ladder_id', $this->ladder->id)->update(['team_map_unlock_games' => 25]);

        foreach ($this->ladder->mapPool->maps()->orderBy('bit_idx')->get() as $i => $qmMap)
        {
            DB::table('qm_maps')->where('id', $qmMap->id)->update(['map_tier' => [1, 1, 3, 3][$i]]);
        }
    }

    public function test_map_tier_and_restricted_alerts_are_both_sent_on_queue_join(): void
    {
        $this->lockMapTiers();
        $player = $this->join('rookie', true);

        $warning = $this->request($player)->json('warning');

        $this->assertStringContainsString("until you've played 25 games", $warning);
        $this->assertStringContainsString(self::ALERT, $warning);
        $this->assertNull($this->request($player)->json('warning'));
    }

    public function test_in_range_match_uses_a_tier_one_map_when_map_tiers_are_locked(): void
    {
        $this->lockMapTiers();

        $types = $this->pollTwice($this->makeGroup(1250, 1280, 1290));

        $this->assertSame(['spawn', 'spawn', 'spawn', 'spawn'], $types);
        $this->assertSame(1, (int) QmMatch::first()->map->map_tier);
    }

    public function test_in_range_group_is_not_matched_when_only_locked_map_tiers_are_left(): void
    {
        $this->lockMapTiers();

        $this->pollTwice($this->makeGroup(1250, 1280, 1290), [-2, -2, 1, 1]);

        $this->assertSame(4, QmQueueEntry::count());
        $this->assertSame(0, QmMatch::count());
    }

    public function test_out_of_range_group_is_not_matched_when_map_tiers_are_locked(): void
    {
        $this->lockMapTiers();

        $this->pollTwice($this->makeGroup(1500, 1500, 1500));

        $this->assertSame(4, QmQueueEntry::count());
        $this->assertSame(0, QmMatch::count());
    }
}
