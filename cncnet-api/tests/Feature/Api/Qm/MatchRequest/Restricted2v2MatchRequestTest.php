<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerAlert;
use App\Models\QmLadderRules;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Models\UserSettings;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            UserSettings::where('user_id', $user->id)->update(['allow_2v2_ladders' => false]);
        }
        $player = $this->makePlayerForLadder($name, $this->ladder, $user);
        $this->makePlayerHistory($player, $this->history);

        return $player;
    }

    private function request(Player $player, string $type = 'match me up')
    {
        return $this->jwtAuth(User::find($player->user_id))->post('/api/v1/qm/tl/' . $player->username, [
            'version' => '1.83',
            'type' => $type,
            'map_bitfield' => 234325324,
            'side' => 1,
            'map_sides' => [1, 1, 1, 1],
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

    public function test_alert_is_sent_again_after_quitting_and_rejoining(): void
    {
        $player = $this->join('rookie', true);

        $this->request($player);
        $this->request($player, 'quit')->assertJson(['type' => 'quit']);

        $this->assertStringContainsString(self::ALERT, $this->request($player)->json('warning'));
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
}
