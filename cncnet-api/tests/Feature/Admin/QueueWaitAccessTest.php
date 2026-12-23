<?php

namespace Tests\Feature\Admin;

use App\Models\GameChatFlag;
use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\QmQueueSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

class QueueWaitAccessTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private Ladder $x;
    private Ladder $y;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->y = Ladder::factory()->create(['name' => 'Zulu ladder']);
        $this->x = Ladder::factory()->create(['name' => 'Alpha ladder']);
    }

    private function userWithRole(string $name, Ladder $ladder, string $role): User
    {
        $user = $this->makeUser($name);
        $ladderAdmin = new LadderAdmin();
        $ladderAdmin->user_id = $user->id;
        $ladderAdmin->ladder_id = $ladder->id;
        $ladderAdmin->admin = $role === 'admin';
        $ladderAdmin->moderator = $role === 'moderator';
        $ladderAdmin->tester = $role === 'tester';
        $ladderAdmin->save();

        return $user;
    }

    private function staff(string $group = User::Moderator): User
    {
        $user = $this->makeUser('staff' . $group);
        $user->group = $group;
        $user->save();

        return $user;
    }

    public function test_site_staff_can_open_every_ladder(): void
    {
        foreach ([User::Moderator, User::Admin, User::God] as $group)
        {
            $user = $this->staff($group);
            foreach ([$this->x, $this->y] as $ladder)
            {
                $this->actingAs($user)->get("/admin/queue-wait/{$ladder->id}")->assertOk();
                $this->actingAs($user)->get("/admin/queue-wait/{$ladder->id}/waiting")->assertOk();
            }
        }
    }

    public function test_ladder_moderator_can_open_only_their_own_ladder(): void
    {
        $user = $this->userWithRole('mod', $this->x, 'moderator');

        $this->actingAs($user)->get("/admin/queue-wait/{$this->x->id}")->assertOk();
        $this->actingAs($user)->get("/admin/queue-wait/{$this->x->id}/waiting")->assertOk();
        $this->actingAs($user)->get("/admin/queue-wait/{$this->y->id}")->assertStatus(401);
        $this->actingAs($user)->get("/admin/queue-wait/{$this->y->id}/waiting")->assertStatus(401);
    }

    public function test_ladder_admin_can_open_their_own_ladder(): void
    {
        $user = $this->userWithRole('boss', $this->y, 'admin');

        $this->actingAs($user)->get("/admin/queue-wait/{$this->y->id}")->assertOk();
    }

    public function test_normal_user_and_ladder_tester_are_denied(): void
    {
        foreach ([$this->makeUser('plain'), $this->userWithRole('tester', $this->x, 'tester')] as $user)
        {
            $this->actingAs($user)->get('/admin/queue-wait')->assertStatus(401);
            $this->actingAs($user)->get("/admin/queue-wait/{$this->x->id}")->assertStatus(401);
            $this->actingAs($user)->get("/admin/queue-wait/{$this->x->id}/waiting")->assertStatus(401);
        }
    }

    public function test_guest_is_sent_to_login(): void
    {
        $this->get('/admin/queue-wait')->assertRedirect('/auth/login');
        $this->get("/admin/queue-wait/{$this->x->id}")->assertRedirect('/auth/login');
        $this->get("/admin/queue-wait/{$this->x->id}/waiting")->assertRedirect('/auth/login');
    }

    public function test_unknown_ladder_is_not_found_for_site_staff(): void
    {
        $this->actingAs($this->staff())->get('/admin/queue-wait/999999')->assertNotFound();
    }

    public function test_opening_without_a_ladder_redirects_to_the_first_allowed_one(): void
    {
        $this->actingAs($this->staff())->get('/admin/queue-wait')
            ->assertRedirect("/admin/queue-wait/{$this->x->id}");
        $this->actingAs($this->userWithRole('mod', $this->y, 'moderator'))->get('/admin/queue-wait')
            ->assertRedirect("/admin/queue-wait/{$this->y->id}");
    }

    public function test_opening_without_a_ladder_redirects_to_the_most_active_allowed_one(): void
    {
        $busiest = Ladder::factory()->create(['name' => 'Mike ladder']);
        foreach ([[$busiest, 3], [$this->y, 1]] as [$ladder, $sessions])
        {
            for ($i = 0; $i < $sessions; $i++)
            {
                QmQueueSession::create(['ladder_id' => $ladder->id, 'player_id' => 1, 'user_id' => 1, 'joined_at' => now()]);
            }
        }
        $moderator = $this->userWithRole('mod', $this->x, 'moderator');
        $role = new LadderAdmin();
        $role->user_id = $moderator->id;
        $role->ladder_id = $this->y->id;
        $role->moderator = true;
        $role->admin = false;
        $role->tester = false;
        $role->save();

        $this->actingAs($this->staff())->get('/admin/queue-wait')
            ->assertRedirect("/admin/queue-wait/{$busiest->id}");
        $this->actingAs($moderator)->get('/admin/queue-wait')
            ->assertRedirect("/admin/queue-wait/{$this->y->id}");
    }

    public function test_responses_are_not_publicly_cacheable(): void
    {
        $user = $this->staff();

        foreach (["/admin/queue-wait/{$this->x->id}", "/admin/queue-wait/{$this->x->id}/waiting"] as $url)
        {
            $cacheControl = $this->actingAs($user)->get($url)->headers->get('Cache-Control');
            $this->assertStringContainsString('private', $cacheControl);
            $this->assertStringNotContainsString('public', $cacheControl);
        }
    }

    public function test_chat_flags_still_show_only_moderated_ladders(): void
    {
        $user = $this->userWithRole('mod', $this->x, 'moderator');
        foreach ([[101, $this->x], [202, $this->y]] as [$gameId, $ladder])
        {
            DB::table('games')->insert(['id' => $gameId, 'ladder_history_id' => 1]);
            GameChatFlag::forceCreate([
                'game_id' => $gameId,
                'ladder_id' => $ladder->id,
                'status' => GameChatFlag::OPEN,
                'reason' => 'word',
                'frame' => 1,
                'seconds' => 1,
                'name' => 'someone',
                'text' => 'hello',
            ]);
        }

        $this->actingAs($user)->get('/admin/chat-flags')
            ->assertOk()->assertSee('Game 101')->assertDontSee('Game 202');
        $this->actingAs($this->makeUser('plain'))->get('/admin/chat-flags')->assertStatus(401);
    }
}
