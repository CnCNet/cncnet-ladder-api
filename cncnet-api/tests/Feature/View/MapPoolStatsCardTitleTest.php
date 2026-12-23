<?php

namespace Tests\Feature\View;

use App\Models\Game;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Map;
use App\Models\QmMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class MapPoolStatsCardTitleTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private const RAW_NAME = 'dawn_3e1a6efe2370f1b26419ece66672b52bf98dc131';

    private Ladder $ladder;
    private LadderHistory $history;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ladder = $this->makeLadder(2);
        $this->history = $this->makeLadderHistory($this->ladder);
    }

    private function makeQmMapWith(string $description, string $mapName, int $tier = 0): QmMap
    {
        $qmMap = QmMap::where('ladder_id', $this->ladder->id)->first();
        $qmMap->description = $description;
        $qmMap->map_tier = $tier;
        $qmMap->save();
        $qmMap->map->name = $mapName;
        $qmMap->map->save();

        return $qmMap->fresh();
    }

    private function addCountedGames(QmMap $qmMap, int $count = 1): void
    {
        $user = $this->makeUser('statsplayer');
        $player = $this->makePlayerForLadder('statsplayer', $this->ladder, $user);

        for ($i = 0; $i < $count; $i++)
        {
            $game = Game::find($this->makeQmMatch($this->ladder, $qmMap)->game_id);
            $reportId = DB::table('game_reports')->insertGetId([
                'game_id' => $game->id,
                'player_id' => $player->id,
                'best_report' => 1,
                'manual_report' => 0,
                'duration' => 100,
                'valid' => 1,
                'finished' => 1,
                'fps' => 30,
                'oos' => 0,
                'clan_id' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $game->ladder_history_id = $this->history->id;
            $game->qm_map_id = $qmMap->id;
            $game->game_report_id = $reportId;
            $game->save();
        }
    }

    private function getStatsPage()
    {
        return $this->get('/ladder/' . now()->format('n-Y') . '/' . $this->ladder->abbreviation . '/map-stats');
    }

    public function test_card_body_shows_games_share_progress_and_image_attributes(): void
    {
        $qmMap = $this->makeQmMapWith('Dawn', self::RAW_NAME);
        $this->addCountedGames($qmMap, 3);

        $response = $this->getStatsPage();

        $response->assertOk();
        $map = $qmMap->map;
        $hash = $map->image_hash ?: $map->hash;
        $response->assertSee('<h3 class="mb-0 text-primary">3</h3>', false);
        $response->assertSee('<h3 class="mb-0 text-success">100%</h3>', false);
        $response->assertSee('style="width: 100%;"', false);
        $response->assertSee("src=\"/images/maps/{$this->ladder->game}/{$hash}.png\"", false);
        $response->assertSee('class="card-img-top"', false);
        $response->assertSee('loading="lazy"', false);
    }

    public function test_card_title_and_alt_use_the_qm_map_description_and_hide_the_raw_name(): void
    {
        $qmMap = $this->makeQmMapWith('Dawn', self::RAW_NAME);
        $this->addCountedGames($qmMap);

        $response = $this->getStatsPage();

        $response->assertOk();
        $response->assertSee('<h5 class="card-title">Dawn</h5>', false);
        $response->assertSee('alt="Dawn"', false);
        $response->assertDontSee(self::RAW_NAME, false);
        $response->assertDontSee('fst-italic', false);
    }

    public function test_description_appears_once_when_only_the_all_maps_tab_is_rendered(): void
    {
        $qmMap = $this->makeQmMapWith('Dawn', self::RAW_NAME, 0);
        $this->addCountedGames($qmMap);

        $content = $this->getStatsPage()->getContent();

        $this->assertSame(1, substr_count($content, 'class="card-title"'));
        $this->assertSame(1, substr_count($content, 'alt="Dawn"'));
    }

    public function test_empty_description_falls_back_to_the_map_name(): void
    {
        $qmMap = $this->makeQmMapWith('', 'Glacier Lake');
        $this->addCountedGames($qmMap);

        $response = $this->getStatsPage();

        $response->assertSee('<h5 class="card-title">Glacier Lake</h5>', false);
        $response->assertSee('alt="Glacier Lake"', false);
    }

    public function test_whitespace_only_description_falls_back_to_the_map_name(): void
    {
        $qmMap = $this->makeQmMapWith('   ', 'Glacier Lake');
        $this->addCountedGames($qmMap);

        $response = $this->getStatsPage();

        $response->assertSee('<h5 class="card-title">Glacier Lake</h5>', false);
        $response->assertSee('alt="Glacier Lake"', false);
    }

    public function test_tiered_map_renders_description_in_both_all_maps_and_tier_tab(): void
    {
        $qmMap = $this->makeQmMapWith('Dawn', self::RAW_NAME, 1);
        $this->addCountedGames($qmMap);

        $content = $this->getStatsPage()->getContent();

        $this->assertSame(2, substr_count($content, '<h5 class="card-title">Dawn</h5>'));
        $this->assertStringNotContainsString(self::RAW_NAME, $content);
    }

    public function test_description_markup_is_escaped(): void
    {
        $qmMap = $this->makeQmMapWith('<b>Dawn</b>', self::RAW_NAME);
        $this->addCountedGames($qmMap);

        $response = $this->getStatsPage();

        $response->assertSee('&lt;b&gt;Dawn&lt;/b&gt;', false);
        $response->assertDontSee('<b>Dawn</b>', false);
    }

    public function test_partial_falls_back_to_map_name_when_description_is_null(): void
    {
        $this->renderPartial(null, 'Glacier Lake', 2, 100, 2)
            ->assertSee('<h5 class="card-title">Glacier Lake</h5>', false)
            ->assertSee('alt="Glacier Lake"', false);
    }

    public function test_partial_dims_card_and_hides_progress_bar_when_there_are_no_games(): void
    {
        $view = $this->renderPartial('Dawn', 'Glacier Lake', 0, 0, 0);

        $view->assertSee('opacity-50', false);
        $view->assertDontSee('progress-bar', false);
    }

    public function test_page_view_uses_the_shared_card_partial_for_both_tabs(): void
    {
        $source = file_get_contents(resource_path('views/ladders/map-pool-stats.blade.php'));

        $this->assertSame(2, substr_count($source, "@include('ladders.components._map-pool-stat-card'"));
        $this->assertStringNotContainsString('card-title', $source);
        $this->assertStringNotContainsString('card-img-top', $source);
    }

    private function renderPartial(?string $description, string $mapName, int $gameCount, int $percentage, int $totalGames)
    {
        $qmMap = new QmMap();
        $qmMap->description = $description;
        $map = new Map();
        $map->name = $mapName;
        $map->hash = 'abc123';
        $ladder = new Ladder();
        $ladder->game = 'ra2';

        return $this->view('ladders.components._map-pool-stat-card', [
            'stat' => [
                'qm_map' => $qmMap,
                'map' => $map,
                'game_count' => $gameCount,
                'percentage' => $percentage,
            ],
            'ladder' => $ladder,
            'totalGames' => $totalGames,
        ]);
    }
}
