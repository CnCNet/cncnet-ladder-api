<?php

namespace Tests\Feature\Admin;

use App\Models\Ban;
use App\Models\IpAddress;
use App\Models\LadderAdmin;
use App\Models\Player;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class AdminBanTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private $ladder;
    private User $mod;
    private User $target;
    private Player $player;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Before the ladder history is made: the page needs one for the current month.
        $this->now = Carbon::parse('2026-12-06 12:00:00');
        Carbon::setTestNow($this->now);

        $this->ladder = $this->makeLadder();
        $this->makeLadderHistory($this->ladder);

        $this->mod = $this->makeUser('plainmod');
        $la = new LadderAdmin;
        $la->ladder_id = $this->ladder->id;
        $la->user_id = $this->mod->id;
        $la->admin = 0;
        $la->moderator = 1;
        $la->tester = 0;
        $la->save();

        $this->target = $this->makeUser('target');
        $this->target->ip_address_id = IpAddress::getID('10.0.0.1');
        $this->target->save();
        $this->player = $this->makePlayerForLadder('targetplayer', $this->ladder, $this->target);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function base(): string
    {
        return "/admin/moderate/{$this->ladder->id}/player/{$this->player->id}";
    }

    private function postNewBan(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->mod)->post($this->base() . '/editban', [
            'ban_type' => Ban::BAN24H,
            'admin_id' => $this->mod->id,
            'user_id' => $this->target->id,
            'expires' => '',
            'start_ban' => 1,
            'end_ban' => 'false',
            'ip_address_id' => $this->target->ip_address_id,
            'internal_note' => 'internal',
            'plubic_reason' => 'Toxic chat',
        ]);
    }

    public function test_ladder_mod_sees_the_24_hour_ban_button_before_the_48_hour_button(): void
    {
        $response = $this->actingAs($this->mod)->get($this->base())->assertOk();
        $html = $response->getContent();

        $this->assertMatchesRegularExpression(
            '#<a class="btn btn-sm btn-danger mb-2"\s+href="[^"]*/newban/4">\s*24 Hour Ban</a>#',
            $html
        );
        $response->assertSeeInOrder(['12 Hour', '24 Hour Ban', '48 Hour Ban'], false);
    }

    public function test_user_who_is_not_a_mod_gets_401_and_no_ban_is_created(): void
    {
        $outsider = $this->makeUser('outsider');

        $this->actingAs($outsider)->get($this->base())->assertStatus(401);
        $this->actingAs($outsider)->get($this->base() . '/newban/4')->assertStatus(401);
        $this->actingAs($outsider)->post($this->base() . '/editban', [
            'ban_type' => Ban::BAN24H,
            'admin_id' => $outsider->id,
            'user_id' => $this->target->id,
            'start_ban' => 1,
            'internal_note' => 'x',
            'plubic_reason' => 'y',
        ])->assertStatus(401);

        $this->assertSame(0, Ban::count());
    }

    public function test_new_24_hour_ban_page_shows_its_description_reason_field_and_start_flag(): void
    {
        $html = $this->actingAs($this->mod)->get($this->base() . '/newban/4')->assertOk()->getContent();

        $this->assertStringContainsString('24 Hours - Starts immediately', $html);
        $this->assertStringContainsString('plubic_reason', $html);
        $this->assertMatchesRegularExpression('#name="start_ban"[^>]*value="1"|value="1"[^>]*name="start_ban"#', $html);
    }

    public function test_posting_a_new_24_hour_ban_starts_it_and_the_history_lists_it(): void
    {
        $this->postNewBan()
            ->assertRedirect($this->base())
            ->assertSessionHas('success', 'Ban Starts immediately');

        $this->assertSame(1, Ban::where('user_id', $this->target->id)->count());
        $ban = Ban::where('user_id', $this->target->id)->first();
        $this->assertSame(4, (int) $ban->ban_type);
        $this->assertTrue($ban->expires->equalTo($this->now->copy()->addHours(24)));

        $html = $this->actingAs($this->mod)->get($this->base())->assertOk()->getContent();
        $this->assertStringContainsString('24 Hours', $html);
    }

    public function test_ending_an_active_24_hour_ban_sets_expiry_to_now_and_unblocks_the_user(): void
    {
        Carbon::setTestNow($this->now->copy()->subHour());
        $ban = new Ban([
            'admin_id' => $this->mod->id,
            'user_id' => $this->target->id,
            'ban_type' => Ban::BAN24H,
            'internal_note' => 'internal',
            'plubic_reason' => 'Toxic chat',
        ]);
        $ban->checkStartBan(true);
        Carbon::setTestNow($this->now);

        $this->actingAs($this->mod)->post($this->base() . '/editban/' . $ban->id, [
            'ban_type' => Ban::BAN24H,
            'end_ban' => 1,
        ])->assertRedirect($this->base())->assertSessionHas('success', 'Ban has ended.');

        $this->assertTrue($ban->fresh()->expires->equalTo($this->now));
        $this->assertNull($this->target->fresh()->getBan(true));
    }
}
