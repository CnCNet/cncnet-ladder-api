<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerCache;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class AdminEditPlayerNameTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private Ladder $ladder;
    private LadderHistory $history;
    private User $god;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ladder = $this->makeLadder(2);
        $this->history = $this->makeLadderHistory($this->ladder);
        $this->god = $this->makeGod('godadmin');
    }

    private function makeGod(string $name): User
    {
        $user = $this->makeUser($name);
        DB::table('users')->where('id', $user->id)->update(['group' => User::God]);

        return $user->fresh();
    }

    private function makeCache(Player $player, LadderHistory $history, string $name): PlayerCache
    {
        return PlayerCache::forceCreate([
            'ladder_history_id' => $history->id,
            'player_id' => $player->id,
            'player_name' => $name,
            'points' => 0,
            'wins' => 0,
            'games' => 0,
            'percentile' => 0,
            'fps' => 0,
        ]);
    }

    private function makePastHistory(int $monthsAgo): LadderHistory
    {
        $start = now()->subMonths($monthsAgo)->startOfMonth();

        return LadderHistory::factory()->create([
            'ladder_id' => $this->ladder->id,
            'starts' => $start,
            'ends' => $start->copy()->endOfMonth(),
            'short' => $start->format('n-Y'),
        ]);
    }

    private function newPlayer(string $name, ?Ladder $ladder = null): Player
    {
        return $this->makePlayerForLadder($name, $ladder ?? $this->ladder, $this->makeUser('u_' . $name));
    }

    private function renameUrl($ladderId, $playerId): string
    {
        return "/admin/moderate/{$ladderId}/player/{$playerId}/editName";
    }

    private function rename(Player $player, string $newName, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->god)->post($this->renameUrl($this->ladder->id, $player->id), [
            'history_id' => $this->history->id,
            'player_id' => $player->id,
            'player_name' => $newName,
        ]);
    }

    public function test_rename_updates_player_and_cached_name_in_every_month(): void
    {
        $elim = $this->newPlayer('Elim');
        $other = $this->newPlayer('Other');
        $c1 = $this->makeCache($elim, $this->history, 'Elim');
        $c2 = $this->makeCache($elim, $this->makePastHistory(1), 'Elim');
        $c3 = $this->makeCache($elim, $this->makePastHistory(2), 'Elim');
        $oc = $this->makeCache($other, $this->history, 'Other');

        $this->rename($elim, 'Vini_')
            ->assertRedirect("/ladder/{$this->history->short}/{$this->ladder->abbreviation}/player/Vini_")
            ->assertSessionHas('success', 'Player name has been updated to Vini_');

        $this->assertSame('Vini_', $elim->fresh()->username);
        foreach ([$c1, $c2, $c3] as $c)
        {
            $this->assertSame('Vini_', $c->fresh()->player_name);
        }
        $this->assertSame('Other', $oc->fresh()->player_name);
    }

    public function test_rename_writes_activity_log_entry(): void
    {
        $elim = $this->newPlayer('Elim');
        $this->makeCache($elim, $this->history, 'Elim');

        $this->rename($elim, 'Vini_');

        $rows = DB::table('activity_log')->where('event', 'player_renamed')->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame($this->god->id, (int) $row->causer_id);
        $this->assertSame(Player::class, $row->subject_type);
        $this->assertSame($elim->id, (int) $row->subject_id);
        $props = json_decode($row->properties, true);
        $this->assertSame('Elim', $props['old_name']);
        $this->assertSame('Vini_', $props['new_name']);
        $this->assertSame($this->ladder->id, (int) $props['ladder_id']);
    }

    public function test_rename_syncs_caches_with_a_single_update(): void
    {
        $elim = $this->newPlayer('Elim');
        $this->makeCache($elim, $this->history, 'Elim');
        $this->makeCache($elim, $this->makePastHistory(1), 'Elim');
        $this->makeCache($elim, $this->makePastHistory(2), 'Elim');

        DB::enableQueryLog();
        $this->rename($elim, 'Vini_');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $updates = $queries->filter(fn ($q) => stripos(ltrim($q), 'update') === 0 && str_contains($q, 'player_caches'));
        $this->assertCount(1, $updates);
    }

    public function test_unknown_player_redirects_back_with_error(): void
    {
        $this->actingAs($this->god)
            ->from('/admin/somewhere')
            ->post($this->renameUrl($this->ladder->id, 999999), [
                'history_id' => $this->history->id,
                'player_name' => 'Vini_',
            ])
            ->assertStatus(302)
            ->assertRedirect('/admin/somewhere')
            ->assertSessionHas('error', 'No existing player found with this player id');

        $this->assertSame(0, DB::table('activity_log')->where('event', 'player_renamed')->count());
    }

    public function test_player_from_another_ladder_is_not_renamed(): void
    {
        $ladder2 = Ladder::factory()->create(['name' => 'Second', 'abbreviation' => 'sl']);
        $foreign = $this->newPlayer('Foreign', $ladder2);

        $this->actingAs($this->god)
            ->from('/admin/somewhere')
            ->post($this->renameUrl($this->ladder->id, $foreign->id), [
                'history_id' => $this->history->id,
                'player_name' => 'Vini_',
            ])
            ->assertRedirect('/admin/somewhere')
            ->assertSessionHas('error', 'No existing player found with this player id');

        $this->assertSame('Foreign', $foreign->fresh()->username);
    }

    public function test_case_only_rename_succeeds(): void
    {
        $elim = $this->newPlayer('elim');
        $cache = $this->makeCache($elim, $this->history, 'elim');

        $this->rename($elim, 'Elim')
            ->assertSessionHas('success', 'Player name has been updated to Elim');

        $this->assertSame('Elim', $elim->fresh()->username);
        $this->assertSame('Elim', $cache->fresh()->player_name);
    }

    public function test_taken_name_is_refused_and_nothing_changes(): void
    {
        $elim = $this->newPlayer('Elim');
        $vini = $this->newPlayer('Vini_');
        $ec = $this->makeCache($elim, $this->history, 'Elim');
        $this->makeCache($vini, $this->history, 'Vini_');

        $this->from('/admin/somewhere');
        $this->rename($elim, 'vini_')
            ->assertSessionHas('error', 'Username vini_ is already taken for this ladder.');

        $this->assertSame('Elim', $elim->fresh()->username);
        $this->assertSame('Elim', $ec->fresh()->player_name);
        $this->assertSame(0, DB::table('activity_log')->where('event', 'player_renamed')->count());
    }

    public function test_whitespace_only_name_is_rejected(): void
    {
        $elim = $this->newPlayer('Elim');
        $cache = $this->makeCache($elim, $this->history, 'Elim');

        $this->rename($elim, '   ')->assertSessionHasErrors('player_name');

        $this->assertSame('Elim', $elim->fresh()->username);
        $this->assertSame('Elim', $cache->fresh()->player_name);
    }

    public function test_surrounding_whitespace_is_trimmed(): void
    {
        $elim = $this->newPlayer('Elim');
        $cache = $this->makeCache($elim, $this->history, 'Elim');

        $this->rename($elim, '  Vini_  ');

        $this->assertSame('Vini_', $elim->fresh()->username);
        $this->assertSame('Vini_', $cache->fresh()->player_name);
    }

    public function test_rename_without_player_caches_succeeds(): void
    {
        $elim = $this->newPlayer('Elim');

        $this->rename($elim, 'Vini_')
            ->assertSessionHas('success', 'Player name has been updated to Vini_');

        $this->assertSame('Vini_', $elim->fresh()->username);
        $this->assertSame(0, PlayerCache::where('player_id', $elim->id)->count());
    }

    public function test_gamemd_ladder_accepts_a_19_character_name(): void
    {
        $elim = $this->newPlayer('Elim');
        $cache = $this->makeCache($elim, $this->history, 'Elim');
        $name = str_repeat('a', 19);

        $this->rename($elim, $name)->assertSessionHas('success', "Player name has been updated to {$name}");

        $this->assertSame($name, $elim->fresh()->username);
        $this->assertSame($name, $cache->fresh()->player_name);
    }

    public function test_gamemd_ladder_rejects_a_20_character_name_and_changes_nothing(): void
    {
        $elim = $this->newPlayer('Elim');
        $cache = $this->makeCache($elim, $this->history, 'Elim');

        $this->rename($elim, str_repeat('a', 20))
            ->assertSessionHasErrors(['player_name' => 'The player name may not be greater than 19 characters.']);

        $this->assertSame('Elim', $elim->fresh()->username);
        $this->assertSame('Elim', $cache->fresh()->player_name);
        $this->assertSame(0, DB::table('activity_log')->where('event', 'player_renamed')->count());
    }

    public function test_19_character_name_with_surrounding_spaces_is_accepted(): void
    {
        $elim = $this->newPlayer('Elim');
        $name = str_repeat('a', 19);

        $this->rename($elim, "  {$name}  ");

        $this->assertSame($name, $elim->fresh()->username);
    }

    public function test_non_gamemd_ladder_accepts_an_11_character_name(): void
    {
        $this->ladder->update(['game' => 'ts']);
        $elim = $this->newPlayer('Elim');
        $name = str_repeat('a', 11);

        $this->rename($elim, $name);

        $this->assertSame($name, $elim->fresh()->username);
    }

    public function test_non_gamemd_ladder_rejects_a_12_character_name(): void
    {
        $this->ladder->update(['game' => 'ts']);
        $elim = $this->newPlayer('Elim');

        $this->rename($elim, str_repeat('a', 12))
            ->assertSessionHasErrors(['player_name' => 'The player name may not be greater than 11 characters.']);

        $this->assertSame('Elim', $elim->fresh()->username);
    }

    public function test_non_moderator_cannot_rename(): void
    {
        $elim = $this->newPlayer('Elim');
        $cache = $this->makeCache($elim, $this->history, 'Elim');
        $plain = $this->makeUser('plainuser');

        $this->rename($elim, 'Vini_', $plain)->assertStatus(401);

        $this->assertSame('Elim', $elim->fresh()->username);
        $this->assertSame('Elim', $cache->fresh()->player_name);
    }
}
