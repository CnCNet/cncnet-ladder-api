<?php

namespace Tests\Feature\Api;

use App\Models\Ladder;
use App\Models\QmLadderRules;
use App\Models\User;
use App\Models\UserSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

class AllowedLaddersRestricted2v2Test extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;
    use JwtAuthHelper;

    private function makeLadder(string $name, string $abbreviation, ?int $range): Ladder
    {
        $ladder = Ladder::factory()->create(['name' => $name, 'abbreviation' => $abbreviation]);
        $ladder->ladder_type = Ladder::TWO_VS_TWO;
        $ladder->save();

        if ($range !== null)
        {
            QmLadderRules::factory()->create(['ladder_id' => $ladder->id, 'restricted_elo_range' => $range]);
        }

        return $ladder;
    }

    private function ladderList(User $user): array
    {
        return $this->jwtAuth($user->fresh())->get('/api/v1/user/ladders')->assertOk()->json();
    }

    private function abbreviations(array $ladders): array
    {
        return array_column($ladders, 'abbreviation');
    }

    public function test_flagged_user_sees_only_2v2_ladders_with_a_range(): void
    {
        $this->makeLadder('Ranged', 'xx', 200);
        $this->makeLadder('Locked', 'yy', 0);
        $this->makeLadder('No rules', 'zz', null);
        $user = $this->makeUser('rookie');
        $this->makeSettings($user, ['allow_2v2_ladders' => false]);

        $list = $this->abbreviations($this->ladderList($user));

        $this->assertContains('xx', $list);
        $this->assertNotContains('yy', $list);
        $this->assertNotContains('zz', $list);
    }

    public function test_user_without_settings_row_sees_2v2_ladders(): void
    {
        $this->makeLadder('Locked', 'yy', 0);

        $this->assertContains('yy', $this->abbreviations($this->ladderList($this->makeUser('nosettings'))));
    }

    public function test_ladder_list_does_not_include_rules(): void
    {
        $this->makeLadder('Ranged', 'xx', 200);
        $user = $this->makeUser('rookie');
        $this->makeSettings($user, ['allow_2v2_ladders' => false]);

        $list = $this->ladderList($user);

        $this->assertNotEmpty($list);
        foreach ($list as $ladder)
        {
            $this->assertArrayNotHasKey('qm_ladder_rules', $ladder);
        }
    }
}
