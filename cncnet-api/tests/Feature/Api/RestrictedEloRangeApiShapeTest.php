<?php

namespace Tests\Feature\Api;

use App\Models\Ladder;
use App\Models\QmLadderRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestrictedEloRangeApiShapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_range_defaults_to_zero(): void
    {
        $ladder = Ladder::factory()->create();
        $rules = QmLadderRules::factory()->create(['ladder_id' => $ladder->id]);

        $this->assertSame(0, (int) $rules->fresh()->restricted_elo_range);
        $this->assertSame(0, QmLadderRules::newDefault($ladder->id)->restricted_elo_range);
    }

    public function test_ladder_api_does_not_expose_admin_only_rules(): void
    {
        $ladder = Ladder::factory()->create();
        QmLadderRules::factory()->create(['ladder_id' => $ladder->id, 'restricted_elo_range' => 200, 'team_map_unlock_games' => 25]);

        $response = $this->get('/api/v1/ladder')->assertOk();

        $this->assertStringContainsString('max_points_difference', $response->getContent());
        $this->assertStringNotContainsString('restricted_elo_range', $response->getContent());
        $this->assertStringNotContainsString('restricted_assumed_elo', $response->getContent());
        $this->assertStringNotContainsString('team_map_unlock_games', $response->getContent());
    }
}
