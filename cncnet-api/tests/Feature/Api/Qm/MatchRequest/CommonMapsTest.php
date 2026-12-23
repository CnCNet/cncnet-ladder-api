<?php

namespace Tests\Feature\Api\Qm\MatchRequest;

use App\Http\Services\QuickMatchService;
use App\Models\QmMapPick;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class CommonMapsTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;
    use JwtAuthHelper;

    private $user;
    private $player;
    private $ladder;
    private $map;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser('test1');
        $this->ladder = $this->makeLadder(2);
        $this->player = $this->makePlayerForLadder('test1', $this->ladder, $this->user);
        $this->map = $this->ladder->mapPool->maps->first();
    }

    private function mapIsAvailable(string $allowedSides, int $mainSide, ?int $pick = null): bool
    {
        $this->map->update(['allowed_sides' => $allowedSides]);

        if ($pick !== null) {
            QmMapPick::create([
                'user_id' => $this->user->id,
                'ladder_id' => $this->ladder->id,
                'qm_map_id' => $this->map->id,
                'side_index' => $pick,
            ]);
        }

        $qmPlayer = $this->makeQmMatchPlayer($this->player, $this->ladder, null, ['chosen_side' => $mainSide]);

        return app(QuickMatchService::class)
            ->getCommonMapsForPlayers($this->ladder->fresh(), collect([(object) ['qmPlayer' => $qmPlayer]]))
            ->contains('id', $this->map->id);
    }

    public function test_unset_map_allowing_main_faction_is_available(): void
    {
        $this->assertTrue($this->mapIsAvailable('-1,0,1', 1));
    }

    public function test_unset_map_forbidding_main_faction_is_excluded(): void
    {
        $this->assertFalse($this->mapIsAvailable('-1,0,1', 2));
        $this->assertFalse($this->mapIsAvailable('-1,0,1', 2, -3));
    }

    public function test_map_forbidding_random_is_excluded_for_random(): void
    {
        $this->assertFalse($this->mapIsAvailable('0,1,2', -1));
        $this->assertFalse($this->mapIsAvailable('0,1,2', 1, -1));
    }

    public function test_allowed_pick_overrides_forbidden_main_faction(): void
    {
        $this->assertTrue($this->mapIsAvailable('-1,0,1', 2, 1));
    }

    public function test_vetoed_map_is_excluded(): void
    {
        $this->assertFalse($this->mapIsAvailable('-1,0,1', 1, -2));
    }

    public function test_client_sending_legacy_map_fields_is_told_to_update(): void
    {
        foreach (['map_bitfield' => 1, 'map_sides' => [0, 0]] as $field => $value) {
            $this->jwtAuth($this->user)
                ->postJson("/api/v1/qm/{$this->ladder->abbreviation}/{$this->player->username}", [
                    'version' => '1.86b',
                    'type' => 'match me up',
                    'side' => 1,
                    $field => $value,
                ])
                ->assertOk()
                ->assertJson(['type' => 'fatal']);
        }
    }
}
