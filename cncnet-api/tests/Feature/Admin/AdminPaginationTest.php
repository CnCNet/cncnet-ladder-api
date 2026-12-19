<?php

namespace Tests\Feature\Admin;

use App\Models\GameChatFlag;
use App\Models\GameObjectSchema;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

class AdminPaginationTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private const BAN_TYPE = 'App\Models\Ban';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function makeLadder(): array
    {
        $ladder = Ladder::factory()->create(['game_object_schema_id' => GameObjectSchema::factory()]);
        $history = LadderHistory::factory()->create([
            'ladder_id' => $ladder->id,
            'starts' => now()->startOfMonth(),
            'ends' => now()->endOfMonth(),
        ]);

        return [$ladder, $history];
    }

    private function flagGames(int $count, string $status): Ladder
    {
        [$ladder, $history] = $this->makeLadder();

        for ($i = 0; $i < $count; $i++)
        {
            $gameId = DB::table('games')->insertGetId([
                'ladder_history_id' => $history->id,
                'wol_game_id' => 0,
                'crat' => 0, 'cred' => '', 'shrt' => 0, 'supr' => 0, 'unit' => 0, 'plrs' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            GameChatFlag::create([
                'game_id' => $gameId,
                'ladder_id' => $ladder->id,
                'reason' => 'word',
                'house' => 0,
                'name' => 'Player' . $i,
                'frame' => 10,
                'seconds' => 1,
                'detail' => 'bad',
                'text' => 'some text',
                'status' => $status,
            ]);
        }

        return $ladder;
    }

    private function logActivities(int $count): void
    {
        for ($i = 0; $i < $count; $i++)
        {
            Activity::create([
                'description' => 'updated ban ' . $i,
                'subject_type' => self::BAN_TYPE,
                'subject_id' => $i + 1,
                'event' => 'updated',
            ]);
        }
    }

    private function assertNoPager($response): void
    {
        $response->assertOk()
            ->assertDontSee('<ul class="pagination">', false)
            ->assertDontSee('Pagination Navigation');
    }

    public function test_chat_flags_with_several_pages_shows_the_shared_pager(): void
    {
        $this->flagGames(26, GameChatFlag::OPEN);
        $mod = $this->makeUser('mod', User::Moderator);

        $this->actingAs($mod)->get('/admin/chat-flags')->assertOk()
            ->assertSee('<ul class="pagination">', false)
            ->assertSee('page-link', false)
            ->assertDontSee('Pagination Navigation');
    }

    public function test_chat_flags_pager_links_keep_the_filters(): void
    {
        $ladder = $this->flagGames(26, GameChatFlag::REVIEWED);
        $mod = $this->makeUser('mod', User::Moderator);

        $this->actingAs($mod)->get("/admin/chat-flags?status=reviewed&ladder={$ladder->id}")->assertOk()
            ->assertSee("status=reviewed&amp;ladder={$ladder->id}&amp;page=2", false);
    }

    public function test_chat_flags_with_one_page_or_no_results_shows_no_pager(): void
    {
        $this->flagGames(1, GameChatFlag::OPEN);
        $mod = $this->makeUser('mod', User::Moderator);

        $this->assertNoPager($this->actingAs($mod)->get('/admin/chat-flags?status=open'));
        $this->assertNoPager($this->actingAs($mod)->get('/admin/chat-flags?status=dismissed'));
    }

    public function test_audit_log_with_several_pages_shows_the_shared_pager(): void
    {
        $this->logActivities(31);
        $admin = $this->makeUser('adm', User::Admin);

        $this->actingAs($admin)->get('/admin/audit-log?model_type=' . urlencode(self::BAN_TYPE) . '&event=updated')
            ->assertOk()
            ->assertSee('<ul class="pagination">', false)
            ->assertSee('page-link', false)
            ->assertDontSee('Pagination Navigation');
    }

    public function test_audit_log_pager_links_keep_the_filters(): void
    {
        $this->logActivities(31);
        $admin = $this->makeUser('adm', User::Admin);

        $this->actingAs($admin)->get('/admin/audit-log?model_type=' . urlencode(self::BAN_TYPE) . '&event=updated')
            ->assertOk()
            ->assertSee('model_type=App%5CModels%5CBan&amp;event=updated&amp;page=2', false);
    }

    public function test_audit_log_with_one_page_or_no_results_shows_no_pager(): void
    {
        $this->logActivities(1);
        $admin = $this->makeUser('adm', User::Admin);

        $this->assertNoPager($this->actingAs($admin)->get('/admin/audit-log?model_type=' . urlencode(self::BAN_TYPE) . '&event=updated'));
        $this->assertNoPager($this->actingAs($admin)->get('/admin/audit-log?model_type=' . urlencode(self::BAN_TYPE) . '&event=nonexistent'));
    }
}
