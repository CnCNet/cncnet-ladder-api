<?php

namespace Tests\Feature\MatchReports;

use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MatchReportFollowUpTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMatch();
    }

    private function followUp(User $user, array $body = ['message' => 'one more thing']): TestResponse
    {
        return $this->actingAs($user)->postJson("/match-reports/{$this->game->id}/messages", $body);
    }

    public function test_a_follow_up_is_stored_on_the_existing_report(): void
    {
        $report = $this->makeReport($this->users['alice']);

        $this->followUp($this->users['alice'], ['message' => 'proof', 'evidence_links' => ['https://a.example']])
            ->assertStatus(201)
            ->assertJsonPath('report.messages_left', 8);

        $message = MatchReportMessage::where('kind', MatchReportMessage::KIND_FOLLOW_UP)->sole();
        $this->assertSame($report->id, (int) $message->match_report_id);
        $this->assertSame(['https://a.example'], $message->evidence_links);
    }

    public function test_a_user_without_a_report_cannot_add_a_message(): void
    {
        $this->makeReport($this->users['alice']);

        $this->followUp($this->users['bob'])->assertStatus(404);

        $this->assertSame(1, MatchReportMessage::count());
    }

    public function test_the_eleventh_message_is_refused(): void
    {
        $report = $this->makeReport($this->users['alice']);
        for ($i = 0; $i < 8; $i++)
        {
            $this->makeFollowUp($report);
        }

        $this->followUp($this->users['alice'])->assertStatus(201);
        $this->followUp($this->users['alice'])->assertStatus(429);

        $this->assertSame(10, MatchReportMessage::count());
    }

    public function test_a_follow_up_cannot_change_anonymity(): void
    {
        $this->makeReport($this->users['alice'], ['is_anonymous' => true]);

        $this->followUp($this->users['alice'], ['message' => 'it is me', 'anonymous' => false])->assertStatus(201);

        $this->assertTrue(MatchReport::sole()->is_anonymous);
    }

    public function test_follow_ups_follow_the_same_rules_as_reports(): void
    {
        $this->makeReport($this->users['alice']);

        $this->followUp($this->users['alice'], ['message' => ''])->assertStatus(422);

        $this->ban($this->users['alice'], now()->addDay());
        $this->followUp($this->users['alice'])->assertStatus(403);

        $this->assertSame(1, MatchReportMessage::count());
    }
}
