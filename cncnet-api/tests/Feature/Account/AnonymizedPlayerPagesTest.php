<?php

namespace Tests\Feature\Account;

use App\Actions\User\AnonymizeUserAction;
use App\Models\PlayerCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AnonymizedPlayerPagesTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private $ladder;
    private $history;
    private $user;
    private $player;
    private $other;

    private int $obLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->obLevel = ob_get_level();
        $this->withoutVite();
        Mail::fake();
        Cache::flush();

        $this->ladder = $this->makeLadder(2);
        $this->history = $this->makeLadderHistory($this->ladder);
        // The player page shows an achievements block on ladders 1 and 8 that needs at least one achievement.
        DB::table('achievements')->insert([
            'achievement_type' => 'IMMEDIATE', 'ladder_id' => $this->ladder->id,
            'achievement_name' => 'Test', 'achievement_description' => 'Test',
        ]);
        $this->user = $this->makeUser('bobby');
        $this->player = $this->makePlayerWithGame($this->user, 'oldbobnick', $this->ladder, $this->history);
        $this->other = $this->makePlayerWithGame($this->makeUser('quinn'), 'quinnnick', $this->ladder, $this->history);
    }

    protected function tearDown(): void
    {
        // Some ladder views leave an output buffer open; close it so the test is not flagged as risky.
        while (ob_get_level() > $this->obLevel)
        {
            ob_end_clean();
        }
        parent::tearDown();
    }

    private function base(): string
    {
        return "/ladder/{$this->history->short}/{$this->ladder->abbreviation}";
    }

    private function counts(): array
    {
        $cache = PlayerCache::where('player_id', $this->player->id)->first();

        return [
            'points' => $cache->points, 'wins' => $cache->wins, 'games' => $cache->games,
            'pgr' => DB::table('player_game_reports')->where('player_id', $this->player->id)->count(),
            'reports' => DB::table('game_reports')->where('player_id', $this->player->id)->count(),
            'games_rows' => DB::table('games')->count(),
        ];
    }

    public function test_profile_game_detail_and_ladder_index_still_render_with_the_new_name_and_unchanged_stats(): void
    {
        $gameId = DB::table('player_game_reports')->where('player_id', $this->player->id)->value('game_id');
        $before = $this->counts();

        app(AnonymizeUserAction::class)->execute($this->user);

        $newName = $this->player->fresh()->username;
        $this->assertMatchesRegularExpression('/^Deleted-[0-9a-f]{8}$/', $newName);

        $profile = $this->get($this->base() . "/player/{$newName}")->assertOk();
        $this->assertStringContainsString($newName, $profile->getContent());
        $this->assertStringNotContainsString('oldbobnick', $profile->getContent());

        $game = $this->get($this->base() . "/games/{$gameId}")->assertOk();
        $this->assertStringContainsString($newName, $game->getContent());
        $this->assertStringNotContainsString('oldbobnick', $game->getContent());

        $index = $this->get($this->base())->assertOk();
        $this->assertStringContainsString($newName, $index->getContent());
        $this->assertStringNotContainsString('oldbobnick', $index->getContent());

        $this->assertSame($before, $this->counts());
    }

    public function test_a_moderator_can_still_open_the_game_detail_page_after_connection_stats_are_removed(): void
    {
        $gameId = DB::table('player_game_reports')->where('player_id', $this->player->id)->value('game_id');
        $qmMatchId = DB::table('games')->where('id', $gameId)->value('qm_match_id');
        DB::table('qm_connection_stats')->insert([
            'qm_match_id' => $qmMatchId, 'player_id' => $this->player->id, 'peer_id' => $this->other->id,
            'ip_address_id' => \App\Models\IpAddress::getID('10.1.1.1'), 'port' => 5000, 'rtt' => 40,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $moderator = $this->makeUser('moddy');
        DB::table('users')->where('id', $moderator->id)->update(['group' => \App\Models\User::Moderator]);

        app(AnonymizeUserAction::class)->execute($this->user);

        $this->assertSame(0, DB::table('qm_connection_stats')->where('player_id', $this->player->id)->count());
        $this->actingAs($moderator->fresh())->get($this->base() . "/games/{$gameId}")->assertOk();
    }

    public function test_ladder_index_search_for_the_old_nickname_finds_nothing(): void
    {
        app(AnonymizeUserAction::class)->execute($this->user);

        $html = $this->get($this->base() . '?search=oldbobnick')->assertOk()->getContent();

        // The search box echoes the term itself, so compare with a term that never matched anyone.
        $nothingFound = $this->get($this->base() . '?search=oldbobnicx')->assertOk()->getContent();
        $this->assertSame(substr_count($nothingFound, 'oldbobnicx'), substr_count($html, 'oldbobnick'));
        $this->assertStringNotContainsString($this->player->fresh()->username, $html);
        $this->assertStringContainsString('quinnnick', $this->get($this->base() . '?search=quinn')->getContent());
    }

    public function test_pages_render_for_a_player_whose_user_has_no_settings_row(): void
    {
        DB::table('user_settings')->where('user_id', $this->user->id)->delete();

        $this->get($this->base() . '/player/oldbobnick')->assertOk();
        $this->get($this->base())->assertOk();
    }
}
