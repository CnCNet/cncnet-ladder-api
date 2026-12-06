<?php

namespace Tests\Feature\Admin;

use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class SyncPlayerCacheNamesCommandTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private array $caches = [];

    protected function setUp(): void
    {
        parent::setUp();
        $ladder = $this->makeLadder(2);
        $h1 = $this->makeLadderHistory($ladder);
        $start = now()->subMonth()->startOfMonth();
        $h2 = LadderHistory::factory()->create([
            'ladder_id' => $ladder->id,
            'starts' => $start,
            'ends' => $start->copy()->endOfMonth(),
            'short' => $start->format('n-Y'),
        ]);

        $vini = $this->makePlayerForLadder('Vini_', $ladder, $this->makeUser('u1'));
        $abc = $this->makePlayerForLadder('Abc', $ladder, $this->makeUser('u2'));
        $ok = $this->makePlayerForLadder('Ok', $ladder, $this->makeUser('u3'));

        $this->caches['vini1'] = $this->makeCache($vini->id, $h1, 'Elim');
        $this->caches['vini2'] = $this->makeCache($vini->id, $h2, 'Elim');
        $this->caches['abc'] = $this->makeCache($abc->id, $h1, 'abc');
        $this->caches['ok'] = $this->makeCache($ok->id, $h1, 'Ok');
    }

    private function makeCache(int $playerId, LadderHistory $history, string $name): PlayerCache
    {
        return PlayerCache::forceCreate([
            'ladder_history_id' => $history->id,
            'player_id' => $playerId,
            'player_name' => $name,
            'points' => 0,
            'wins' => 0,
            'games' => 0,
            'percentile' => 0,
            'fps' => 0,
        ]);
    }

    private function names(): array
    {
        return collect($this->caches)->map(fn ($c) => $c->fresh()->player_name)->all();
    }

    public function test_sync_names_fixes_stale_and_case_only_rows(): void
    {
        $this->artisan('player_cache:sync_names')
            ->expectsOutputToContain('Updated 3')
            ->assertSuccessful();

        $this->assertSame(['vini1' => 'Vini_', 'vini2' => 'Vini_', 'abc' => 'Abc', 'ok' => 'Ok'], $this->names());
    }

    public function test_sync_names_dry_run_lists_and_writes_nothing(): void
    {
        $this->artisan('player_cache:sync_names --dry-run')
            ->expectsOutputToContain('Would update 3')
            ->expectsOutputToContain("'Elim' -> 'Vini_'")
            ->assertSuccessful();

        $this->assertSame(['vini1' => 'Elim', 'vini2' => 'Elim', 'abc' => 'abc', 'ok' => 'Ok'], $this->names());
    }

    public function test_sync_names_second_run_updates_nothing(): void
    {
        $this->artisan('player_cache:sync_names')->expectsOutputToContain('Updated 3')->assertSuccessful();
        $after = $this->names();

        $this->artisan('player_cache:sync_names')->expectsOutputToContain('Updated 0')->assertSuccessful();

        $this->assertSame($after, $this->names());
    }

    public function test_sync_names_ignores_caches_of_missing_players(): void
    {
        $orphan = $this->makeCache(987654, LadderHistory::first(), 'Ghost');

        $this->artisan('player_cache:sync_names')->expectsOutputToContain('Updated 3')->assertSuccessful();

        $this->assertSame('Ghost', $orphan->fresh()->player_name);
    }
}
