<?php

namespace Tests\Feature\Admin;

use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Account\AccountDeletionTestHelpers;
use Tests\TestCase;

class AutomatedPlayerAlertVisibilityTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private Ladder $ladder;
    private LadderHistory $history;
    private User $owner;
    private User $god;
    private Player $player;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->ladder = $this->makeLadder(2);
        $this->history = $this->makeLadderHistory($this->ladder);
        $this->owner = $this->makeUser('owner');
        $this->player = $this->makePlayerWithGame($this->owner, 'alertnick', $this->ladder, $this->history);
        $this->god = $this->makeUser('godadmin');
        DB::table('users')->where('id', $this->god->id)->update(['group' => User::God]);
        $this->god = $this->god->fresh();

        $this->alert('Moderator says hello', false);
        $this->alert('System says tier one', true);
    }

    private function alert(string $message, bool $automated): void
    {
        $a = new PlayerAlert;
        $a->player_id = $this->player->id;
        $a->message = $message;
        $a->automated = $automated;
        $a->expires_at = now()->addDays(30);
        $a->save();
    }

    /** Alert messages the player detail data gives this viewer (the profile view does not render them today). */
    private function profileAlerts(User $as): array
    {
        $data = app(\App\Actions\Player\GetPlayerDetailAction::class)
            ->execute($this->history->short, $this->ladder->abbreviation, 'alertnick', $as);

        return collect($data['alerts'])->pluck('message')->sort()->values()->all();
    }

    public function test_moderate_player_page_lists_only_moderator_alerts(): void
    {
        $html = $this->actingAs($this->god)
            ->get("/admin/moderate/{$this->ladder->id}/player/{$this->player->id}")
            ->assertOk()->getContent();

        $this->assertStringContainsString('Moderator says hello', $html);
        $this->assertStringNotContainsString('System says tier one', $html);
    }

    public function test_owner_gets_both_alerts_in_profile_data(): void
    {
        $this->assertSame(['Moderator says hello', 'System says tier one'], $this->profileAlerts($this->owner));
    }

    public function test_moderator_gets_only_moderator_alerts_in_profile_data(): void
    {
        $this->assertSame(['Moderator says hello'], $this->profileAlerts($this->god));
    }
}
