<?php

namespace Tests\Feature\View;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Account\AccountDeletionTestHelpers;
use Tests\TestCase;

class NicknameLengthHintTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private $ladder;
    private $history;
    private $user;

    private int $obLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->obLevel = ob_get_level();
        $this->withoutVite();
        Cache::flush();

        $this->ladder = $this->makeLadder(2);
        $this->history = $this->makeLadderHistory($this->ladder);
        // The player page shows an achievements block on ladders 1 and 8 that needs at least one achievement.
        DB::table('achievements')->insert([
            'achievement_type' => 'IMMEDIATE', 'ladder_id' => $this->ladder->id,
            'achievement_name' => 'Test', 'achievement_description' => 'Test',
        ]);
        $this->user = $this->makeUser('owner');
        DB::table('users')->where('id', $this->user->id)->update(['group' => User::God]);
        $this->user = $this->user->fresh();
        $this->makePlayerWithGame($this->user, 'hintnick', $this->ladder, $this->history);
    }

    protected function tearDown(): void
    {
        // Some ladder views leave an output buffer open; close it so the test is not flagged as risky.
        while (ob_get_level() > $this->obLevel)
        {
            ob_end_clean();
        }
        parent::tearDown();
    }

    private function inputTag(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*name="' . $name . '"[^>]*>/', $html, $match));

        return $match[0];
    }

    private function assertCreateFormLimit(int $limit): void
    {
        $html = $this->actingAs($this->user)->get('/account/tl/list')->assertOk()->getContent();

        // The first username input belongs to the modal that the button opens.
        $this->assertSame(1, preg_match('/<input type="username"[^>]*>/', $html, $match));
        $this->assertStringContainsString("maxlength=\"{$limit}\"", $match[0]);
        $this->assertStringContainsString("Up to {$limit} characters", $html);
    }

    private function assertEditNameModalLimit(int $limit): void
    {
        $url = "/ladder/{$this->history->short}/tl/player/hintnick";
        $html = $this->actingAs($this->user)->get($url)->assertOk()->getContent();

        $this->assertStringContainsString("maxlength=\"{$limit}\"", $this->inputTag($html, 'player_name'));
        $this->assertStringContainsString("Up to {$limit} characters", $html);
    }

    public function test_create_form_allows_19_characters_on_a_gamemd_ladder(): void
    {
        $this->assertCreateFormLimit(19);
    }

    public function test_create_form_allows_11_characters_on_other_ladders(): void
    {
        $this->ladder->update(['game' => 'ts']);

        $this->assertCreateFormLimit(11);
    }

    public function test_edit_name_modal_allows_19_characters_on_a_gamemd_ladder(): void
    {
        $this->assertEditNameModalLimit(19);
    }

    public function test_edit_name_modal_allows_11_characters_on_other_ladders(): void
    {
        $this->ladder->update(['game' => 'ts']);

        $this->assertEditNameModalLimit(11);
    }
}
