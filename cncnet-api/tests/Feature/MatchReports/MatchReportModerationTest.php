<?php

namespace Tests\Feature\MatchReports;

use App\Models\MatchReportMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MatchReportModerationTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    private User $reporter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMatch();

        $this->reporter = $this->makeUser('carol');
        DB::table('users')->where('id', $this->reporter->id)->update(['alias' => 'CarolAlias']);
        $report = $this->makeReport($this->reporter, ['is_anonymous' => true], 'secret complaint', ['https://a.example']);
        $this->makeFollowUp($report, 'second message')
            ->forceFill(['failed_at' => now(), 'last_error' => 'The Discord thread is locked'])
            ->save();
    }

    private function moderation(User $user): TestResponse
    {
        return $this->actingAs($user)->getJson("/match-reports/{$this->game->id}/moderation");
    }

    private function assertNotStored(TestResponse $response): void
    {
        $header = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $header);
        $this->assertStringContainsString('private', $header);
        $this->assertStringNotContainsString('public', $header);
    }

    public function test_a_ladder_mod_sees_the_real_reporter_messages_and_delivery_status(): void
    {
        $response = $this->moderation($this->makeMod('mod'))->assertOk()
            ->assertJsonPath('reports.0.tag', 'Griefing')
            ->assertJsonPath('reports.0.reported_player', 'bob')
            ->assertJsonPath('reports.0.reporter', ['id' => $this->reporter->id, 'name' => 'CarolAlias'])
            ->assertJsonPath('reports.0.is_anonymous', true)
            ->assertJsonPath('reports.0.messages.0.body', 'secret complaint')
            ->assertJsonPath('reports.0.messages.0.evidence_links', ['https://a.example'])
            ->assertJsonPath('reports.0.messages.0.status', 'pending')
            ->assertJsonPath('reports.0.messages.1.status', 'failed')
            ->assertJsonPath('reports.0.messages.1.last_error', 'The Discord thread is locked')
            ->assertJsonPath('notes', []);

        $this->assertNotStored($response);
    }

    public function test_reports_stay_visible_after_the_ladder_switch_is_turned_off(): void
    {
        $this->setSwitch(false);
        $thread = DB::table('match_report_threads')->value('id');
        MatchReportMessage::create(['match_report_thread_id' => $thread, 'kind' => MatchReportMessage::KIND_WASHED]);

        $this->moderation($this->makeMod('mod'))->assertOk()
            ->assertJsonCount(1, 'reports')
            ->assertJsonPath('notes.0.kind', 'washed')
            ->assertJsonPath('notes.0.status', 'pending');
    }

    public function test_everyone_but_the_ladders_mods_is_refused(): void
    {
        $this->getJson("/match-reports/{$this->game->id}/moderation")->assertStatus(401);

        $otherLadder = \App\Models\Ladder::factory()->create(['game_object_schema_id' => $this->ladder->game_object_schema_id]);

        foreach ([$this->makeMod('othermod', $otherLadder), $this->users['alice'], $this->reporter] as $user)
        {
            $response = $this->moderation($user)->assertStatus(403);
            $this->assertStringNotContainsString('secret complaint', $response->getContent());
            $this->assertStringNotContainsString('CarolAlias', $response->getContent());
            $this->assertNotStored($response);
        }
    }
}
