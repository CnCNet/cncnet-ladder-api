<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Http\Services\QuickMatchService;
use App\Http\Services\TwitchService;
use App\Models\QmMatch;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class YouTubeLiveMarkingTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $ladder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ladder = $this->makeLadder(2);
    }

    private function queue(User $user, string $playerName)
    {
        $player = $this->makePlayerForLadder($playerName, $this->ladder, $user);
        $lh = $this->ladder->currentHistory() ?? $this->makeLadderHistory($this->ladder);
        $this->makePlayerHistory($player, $lh);

        $this->jwtAuth($user)->post('/api/v1/qm/' . $this->ladder->abbreviation . '/' . $playerName, [
            'version' => '1.83',
            'type' => 'match me up',
            'map_bitfield' => 234325324,
            'side' => 1,
        ])->assertOk();

        return QmMatchPlayer::where('player_id', $player->id)->firstOrFail();
    }

    public function test_flagged_player_without_twitch_profile_is_marked_youtube_live_only(): void
    {
        $user = $this->makeUser('flagged');
        DB::table('users')->where('id', $user->id)->update(['streams_on_youtube' => true]);

        $row = $this->queue($user->fresh(), 'flagged');

        $this->assertTrue($row->youtube_live_at_start);
        $this->assertFalse($row->twitch_live_at_start);
    }

    public function test_unflagged_player_is_not_marked_youtube_live(): void
    {
        $row = $this->queue($this->makeUser('plain'), 'plain');

        $this->assertFalse($row->youtube_live_at_start);
    }

    public function test_flagged_admin_who_only_observes_gets_no_youtube_marker(): void
    {
        $user = $this->makeUser('flaggedadmin');
        DB::table('users')->where('id', $user->id)->update([
            'streams_on_youtube' => true,
            'group' => User::Admin,
            'twitch_profile' => 'someone',
        ]);
        DB::table('user_settings')->where('user_id', $user->id)->update(['observer_mode' => 'observe_only']);
        Http::fake();

        $row = $this->queue($user->fresh(), 'flaggedadmin');

        $this->assertTrue($row->is_observer);
        $this->assertFalse($row->youtube_live_at_start);
    }

    public function test_flagged_player_without_twitch_profile_triggers_no_twitch_call_or_http_request(): void
    {
        Http::fake();
        $service = app(QuickMatchService::class);
        $twitchProp = new ReflectionProperty(QuickMatchService::class, 'twitchService');
        $twitchProp->setAccessible(true);
        $spy = new class extends TwitchService {
            public int $calls = 0;
            public function isUserLive(string $username): bool
            {
                $this->calls++;
                return false;
            }
        };
        $twitchProp->setValue($service, $spy);
        $this->app->instance(QuickMatchService::class, $service);

        $user = $this->makeUser('flaggednotwitch');
        DB::table('users')->where('id', $user->id)->update(['streams_on_youtube' => true]);
        $this->queue($user->fresh(), 'flaggednotwitch');

        $this->assertSame(0, $spy->calls);
        Http::assertNothingSent();
    }

    public function test_converting_a_row_to_observer_at_match_creation_clears_the_youtube_marker(): void
    {
        $user = $this->makeUser('convert');
        DB::table('users')->where('id', $user->id)->update(['streams_on_youtube' => true]);
        $row = $this->queue($user->fresh(), 'convert');
        $this->assertTrue($row->youtube_live_at_start);

        $qmMap = \App\Models\QmMap::where('ladder_id', $this->ladder->id)->first();
        $qmMatch = $this->makeQmMatch($this->ladder, $qmMap);
        $entry = QmQueueEntry::where('qm_match_player_id', $row->id)->firstOrFail();
        $entry->setRelation('qmPlayer', $row);

        $method = new ReflectionMethod(QuickMatchService::class, 'setObserversSpawns');
        $method->setAccessible(true);
        $colors = 1;
        $method->invokeArgs(app(QuickMatchService::class), [collect([$entry]), $qmMatch, &$colors]);

        $row->refresh();
        $this->assertTrue($row->is_observer);
        $this->assertFalse($row->youtube_live_at_start);
    }
}
