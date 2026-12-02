<?php

namespace Tests\Feature\Api\Qm;

use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmMap;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class ActiveMatchesTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private Ladder $ladder;

    /** @return array<int, Player> */
    private function spawnMatch(string $ladderType, int $playerCount, array $rowAttributes = [], array $userAttributes = []): array
    {
        $this->ladder = $this->makeLadder($playerCount, $ladderType === Ladder::TWO_VS_TWO);
        $this->ladder->ladder_type = $ladderType;
        $this->ladder->save();
        $this->ladder->refresh();

        $this->makeLadderHistory($this->ladder);
        $qmMatch = $this->makeQmMatch($this->ladder, QmMap::where('ladder_id', $this->ladder->id)->first());
        DB::table('qm_matches')->where('id', $qmMatch->id)->update(['created_at' => Carbon::now()->subSeconds(30)]);

        $players = [];
        for ($i = 1; $i <= $playerCount; $i++)
        {
            $user = $this->makeUser('user' . $i);
            if (isset($userAttributes[$i]))
            {
                DB::table('users')->where('id', $user->id)->update($userAttributes[$i]);
            }
            $player = $this->makePlayerForLadder('RealName' . $i, $this->ladder, $user);
            $players[$i] = $player;

            DB::table('qm_match_players')->insert(array_merge([
                'waiting' => false,
                'player_id' => $player->id,
                'ladder_id' => $this->ladder->id,
                'map_bitfield' => 0, 'chosen_side' => 0, 'actual_side' => 0, 'tier' => 1,
                'qm_match_id' => $qmMatch->id,
                'color' => $i,
                'team' => $ladderType === Ladder::TWO_VS_TWO ? ($i <= $playerCount / 2 ? 'A' : 'B') : null,
                'created_at' => now(), 'updated_at' => now(),
            ], $rowAttributes[$i] ?? []));
        }

        DB::table('qm_match_states')->insert([
            'player_id' => $players[1]->id, 'qm_match_id' => $qmMatch->id, 'state_type_id' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $players;
    }

    private function fetchPlayers(): array
    {
        $res = $this->getJson('/api/v1/qm/ladder/' . $this->ladder->abbreviation . '/active_matches')->assertOk();
        return $res->json($this->ladder->abbreviation . '.0.players');
    }

    public function test_team_match_reveals_name_of_youtube_live_player_and_masks_others(): void
    {
        $this->spawnMatch(Ladder::TWO_VS_TWO, 4, [2 => ['youtube_live_at_start' => true]]);

        $players = collect($this->fetchPlayers());

        $this->assertSame(1, $players->where('playerName', 'RealName2')->count());
        $this->assertSame(0, $players->where('playerName', 'RealName1')->count());
        $this->assertSame(3, $players->filter(fn ($p) => preg_match('/^Player\d+$/', $p['playerName']))->count());
    }

    public function test_one_vs_one_match_reveals_name_of_youtube_live_player_and_masks_others(): void
    {
        $this->spawnMatch(Ladder::ONE_VS_ONE, 2, [1 => ['youtube_live_at_start' => true]]);

        $players = $this->fetchPlayers();

        $this->assertSame('RealName1', $players[0]['playerName']);
        $this->assertMatchesRegularExpression('/^Player\d+$/', $players[1]['playerName']);
    }

    public function test_youtube_profile_is_full_url_or_null(): void
    {
        $this->spawnMatch(Ladder::ONE_VS_ONE, 2, [], [1 => ['youtube_profile' => '@KirovReporting']]);

        $players = $this->fetchPlayers();

        $this->assertSame('https://youtube.com/@KirovReporting', $players[0]['youtubeProfile']);
        $this->assertNull($players[1]['youtubeProfile']);
    }

    public function test_team_entries_include_youtube_profile(): void
    {
        $this->spawnMatch(Ladder::TWO_VS_TWO, 4, [], [1 => ['youtube_profile' => '@KirovReporting']]);

        $players = collect($this->fetchPlayers());

        $this->assertSame(1, $players->where('youtubeProfile', 'https://youtube.com/@KirovReporting')->count());
        $this->assertSame(3, $players->whereNull('youtubeProfile')->count());
    }

    public function test_flagged_user_without_youtube_profile_is_live_with_null_profile_and_real_name(): void
    {
        $this->spawnMatch(Ladder::ONE_VS_ONE, 2, [1 => ['youtube_live_at_start' => true]], [1 => ['streams_on_youtube' => true]]);

        $entry = $this->fetchPlayers()[0];

        $this->assertNull($entry['youtubeProfile']);
        $this->assertTrue($entry['liveAtStart']);
        $this->assertSame('RealName1', $entry['playerName']);
    }

    public function test_live_at_start_combines_twitch_and_youtube_markers(): void
    {
        $this->spawnMatch(Ladder::ONE_VS_ONE, 2, [1 => ['youtube_live_at_start' => true], 2 => ['twitch_live_at_start' => true]]);

        $players = $this->fetchPlayers();

        $this->assertTrue($players[0]['liveAtStart']);
        $this->assertFalse($players[0]['twitchLiveAtStart']);
        $this->assertTrue($players[1]['liveAtStart']);
        $this->assertTrue($players[1]['twitchLiveAtStart']);
    }

    public function test_live_at_start_is_false_when_no_marker_is_set(): void
    {
        $this->spawnMatch(Ladder::ONE_VS_ONE, 2);

        $players = $this->fetchPlayers();

        $this->assertFalse($players[0]['liveAtStart']);
        $this->assertFalse($players[0]['twitchLiveAtStart']);
    }

    public function test_existing_one_vs_one_keys_keep_their_values_and_only_two_keys_are_added(): void
    {
        $this->spawnMatch(Ladder::ONE_VS_ONE, 2, [1 => ['twitch_live_at_start' => true]], [1 => ['twitch_profile' => 'somestreamer']]);

        $entry = $this->fetchPlayers()[0];

        $this->assertEqualsCanonicalizing(
            ['playerName', 'playerFaction', 'playerColor', 'playerTeam', 'twitchProfile', 'twitchLiveAtStart', 'youtubeProfile', 'liveAtStart'],
            array_keys($entry)
        );
        $this->assertSame('RealName1', $entry['playerName']);
        $this->assertSame(1, $entry['playerColor']);
        $this->assertSame('somestreamer', $entry['twitchProfile']);
        $this->assertTrue($entry['twitchLiveAtStart']);
    }
}
