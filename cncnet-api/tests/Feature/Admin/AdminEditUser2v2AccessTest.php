<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

class AdminEditUser2v2AccessTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_edit_user_page_explains_2v2_checkbox_is_a_skill_gate_not_a_ban(): void
    {
        $admin = $this->makeUser('adm', User::Admin);
        $target = $this->makeUser('target');
        $this->makeSettings($target);

        $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()
            ->assertSee('id="allow_2v2_ladders"', false)
            ->assertSee('Unrestricted 2v2 matchmaking')
            ->assertSee('practice in unranked 2v2 first')
            ->assertSee('not a ban');
    }

    public function test_edit_user_page_explains_restricted_elo_range(): void
    {
        $admin = $this->makeUser('adm', User::Admin);
        $target = $this->makeUser('target');
        $this->makeSettings($target);

        $this->actingAs($admin)->get("/admin/users/edit/{$target->id}")->assertOk()
            ->assertSee('restricted ELO range')
            ->assertSee('locked out of 2v2 ladders where that range is 0')
            ->assertSee('not a ban');
    }

    public function test_unticking_2v2_checkbox_still_locks_ranked_2v2(): void
    {
        $admin = $this->makeUser('adm', User::Admin);
        $target = $this->makeUser('target');
        $this->makeSettings($target, ['allow_2v2_ladders' => 1]);

        $this->actingAs($admin)->post("/admin/users/edit/{$target->id}", ['userId' => $target->id])->assertOk();

        $this->assertEquals(0, $this->settingsOf($target)->allow_2v2_ladders);
    }
}
