<?php

namespace Tests\Feature\Services;

use App\Models\Ladder;
use App\Models\QmLadderRules;
use App\Models\User;
use App\Models\UserTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class UserTierRatingTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private $user;
    private $otherLadder;
    private $ladder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->makeUser('owner');
        $this->otherLadder = Ladder::factory()->create(['abbreviation' => 'other']);
        QmLadderRules::factory()->create(['ladder_id' => $this->otherLadder->id]);
        $this->ladder = $this->makeLadder(2);
        $this->setTier2Rating(1300);
    }

    private function setTier2Rating(int $rating): void
    {
        DB::table('qm_ladder_rules')->where('ladder_id', $this->ladder->id)->update(['tier2_rating' => $rating]);
        $this->ladder = Ladder::find($this->ladder->id);
    }

    private function rate(User $user, Ladder $ladder, int $rating): void
    {
        DB::table('user_ratings')->insert([
            'user_id' => $user->id,
            'ladder_id' => $ladder->id,
            'rating' => $rating,
            'deviation' => 50,
            'elo_rank' => 1,
            'alltime_rank' => 1,
            'rated_games' => 100,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_first_tier_uses_the_rating_on_that_ladder(): void
    {
        $this->rate($this->user, $this->otherLadder, 1000);
        $this->rate($this->user, $this->ladder, 1500);

        $this->assertEquals(1, $this->user->getUserLadderTier($this->ladder)->tier);
        $this->assertDatabaseHas('user_tiers', ['user_id' => $this->user->id, 'ladder_id' => $this->ladder->id, 'tier' => 1]);
    }

    public function test_low_rating_gives_tier_two_when_the_default_rating_would_not(): void
    {
        $this->setTier2Rating(1100);
        $this->rate($this->user, $this->ladder, 1000);

        $this->assertEquals(2, $this->user->getUserLadderTier($this->ladder)->tier);
    }

    public function test_user_without_a_rating_on_the_ladder_uses_the_default_rating(): void
    {
        $this->rate($this->user, $this->otherLadder, 1500);

        $this->assertEquals(2, $this->user->getUserLadderTier($this->ladder)->tier);
    }

    public function test_duplicate_account_uses_the_primary_accounts_rating(): void
    {
        $duplicate = $this->makeUser('duplicate');
        DB::table('users')->where('id', $duplicate->id)->update(['primary_user_id' => $this->user->id]);
        $this->rate($this->user, $this->ladder, 1500);

        $this->assertEquals(1, User::find($duplicate->id)->getUserLadderTier($this->ladder)->tier);
    }

    public function test_saved_tier_is_kept(): void
    {
        UserTier::createNew($this->user->id, $this->ladder->id, 2);
        $this->rate($this->user, $this->ladder, 1500);

        $this->assertEquals(2, $this->user->getUserLadderTier($this->ladder)->tier);
    }

    public function test_new_player_history_uses_the_rating_on_that_ladder(): void
    {
        $this->rate($this->user, $this->otherLadder, 1000);
        $this->rate($this->user, $this->ladder, 1500);
        $player = $this->makePlayerForLadder('alpha', $this->ladder, $this->user);
        $history = $this->makeLadderHistory($this->ladder);
        DB::table('player_histories')->where('player_id', $player->id)->delete();

        $this->assertEquals(1, $player->playerHistory($history)->tier);
    }
}
