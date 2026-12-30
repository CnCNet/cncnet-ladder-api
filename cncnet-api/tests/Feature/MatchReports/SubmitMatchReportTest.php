<?php

namespace Tests\Feature\MatchReports;

use App\Models\Ladder;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\MatchReportThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SubmitMatchReportTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->setUpMatch();
    }

    private function submit(?User $user = null, array $overrides = [], $game = null): TestResponse
    {
        return $this->actingAs($user ?? $this->users['alice'])
            ->postJson('/match-reports/' . ($game ?? $this->game)->id, $this->newReportBody($overrides));
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, MatchReport::count());
        $this->assertSame(0, MatchReportMessage::count());
    }

    public function test_a_valid_report_is_saved_with_a_pending_message_and_nothing_is_sent(): void
    {
        $this->configureWebhook();

        $this->submit(overrides: ['anonymous' => true])->assertStatus(201)->assertJsonPath('report.tag', 'Griefing');

        $report = MatchReport::sole();
        $this->assertSame($this->game->id, (int) $report->game_id);
        $this->assertSame($this->players['bob']->id, (int) $report->reported_player_id);
        $this->assertTrue($report->is_anonymous);
        $message = MatchReportMessage::sole();
        $this->assertSame('bob griefed the game', $message->body);
        $this->assertSame('pending', $message->status());
        $this->assertNull(MatchReportThread::sole()->discord_thread_id);
        Http::assertNothingSent();
    }

    public function test_a_report_without_a_player_is_accepted_with_up_to_three_links(): void
    {
        $links = ['http://a.example/1', 'https://b.example/2', 'https://c.example/3'];

        $this->submit(overrides: ['reported_player_id' => null, 'evidence_links' => $links])->assertStatus(201);

        $this->assertNull(MatchReport::sole()->reported_player_id);
        $this->assertSame($links, MatchReportMessage::sole()->evidence_links);
    }

    public function test_each_invalid_value_is_refused_and_nothing_is_stored(): void
    {
        $stranger = $this->makePlayerForLadder('carol', $this->ladder, $this->makeUser('carol'));

        $cases = [
            ['message', ['message' => '']],
            ['message', ['message' => str_repeat('a', 1001)]],
            ['tag', ['tag' => 'cheating']],
            ['reported_player_id', ['reported_player_id' => $stranger->id]],
            ['evidence_links', ['evidence_links' => array_fill(0, 4, 'http://a.example')]],
            ['evidence_links.0', ['evidence_links' => ['not a link']]],
            ['evidence_links.0', ['evidence_links' => ['ftp://a.example/file']]],
            ['evidence_links.0', ['evidence_links' => ['http://a.example/' . str_repeat('a', 500)]]],
        ];

        foreach ($cases as [$field, $overrides])
        {
            $this->submit(overrides: $overrides)->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->assertNothingStored();
    }

    public function test_a_message_of_exactly_one_thousand_characters_is_accepted_with_crlf_counted_once(): void
    {
        $this->submit(overrides: ['message' => str_repeat('a', 498) . "\r\n" . str_repeat('b', 501)])->assertStatus(201);

        $this->assertSame(1000, mb_strlen(MatchReportMessage::sole()->body));
    }

    public function test_a_second_report_on_the_match_is_refused_also_from_a_linked_account(): void
    {
        $this->submit()->assertStatus(201);
        $this->submit()->assertStatus(409);

        $duplicate = $this->makeUser('alice2');
        $this->link($this->users['alice'], $duplicate);
        $this->submit($duplicate)->assertStatus(409);

        $this->assertSame(1, MatchReport::count());
    }

    public function test_reports_made_before_accounts_were_linked_are_both_kept(): void
    {
        $this->submit()->assertStatus(201);
        $this->submit($this->users['bob'])->assertStatus(201);
        $this->link($this->users['alice'], $this->users['bob']);

        foreach (['alice', 'bob'] as $name)
        {
            $this->actingAs($this->users[$name])->getJson("/match-reports/{$this->game->id}/state")
                ->assertJsonPath('report.tag', 'Griefing');
        }
        $this->assertSame(2, MatchReport::count());
    }

    public function test_an_unverified_user_is_told_to_verify_their_email(): void
    {
        DB::table('users')->where('id', $this->users['alice']->id)->update(['email_verified' => 0]);

        $response = $this->submit($this->users['alice']->fresh())->assertStatus(403);

        $this->assertStringContainsString('Verify your email', $response->json('message'));
        $this->assertNothingStored();
    }

    public function test_an_active_ban_on_the_account_or_a_linked_one_is_refused_with_one_wording(): void
    {
        $this->ban($this->users['alice'], now()->addDay(), \App\Models\Ban::BAN_SHADOW);
        $shadow = $this->submit()->assertStatus(403)->json('message');

        $duplicate = $this->makeUser('bob2');
        $this->link($this->users['bob'], $duplicate);
        $this->ban($duplicate, now()->addDay(), \App\Models\Ban::BAN48H);
        $linked = $this->submit($this->users['bob'])->assertStatus(403)->json('message');

        $this->assertSame('This account cannot submit match reports.', $shadow);
        $this->assertSame($shadow, $linked);
        $this->assertNothingStored();
    }

    public function test_a_user_whose_bans_have_expired_may_report(): void
    {
        $this->ban($this->users['alice'], now()->subMinute());

        $this->submit()->assertStatus(201);
    }

    public function test_matches_older_than_fourteen_days_are_refused(): void
    {
        DB::table('games')->where('id', $this->game->id)->update(['created_at' => now()->subDays(14)->subMinute()]);
        $response = $this->submit()->assertStatus(422);
        $this->assertStringContainsString('too old', $response->json('message'));
        $this->assertNothingStored();

        DB::table('games')->where('id', $this->game->id)->update(['created_at' => now()->subDays(13)]);
        $this->submit()->assertStatus(201);
    }

    public function test_matches_that_cannot_be_reported_are_not_found(): void
    {
        $this->setSwitch(false);
        $this->submit()->assertStatus(404);
        // An invalid body does not change that.
        $this->submit(overrides: ['tag' => 'nope'])->assertStatus(404);
        $this->setSwitch(true);

        DB::table('ladders')->where('id', $this->ladder->id)->update(['clans_allowed' => 1]);
        $this->submit()->assertStatus(404);
        DB::table('ladders')->where('id', $this->ladder->id)->update(['clans_allowed' => 0, 'ladder_type' => Ladder::CLAN_MATCH]);
        $this->submit()->assertStatus(404);
        DB::table('ladders')->where('id', $this->ladder->id)->update(['ladder_type' => Ladder::ONE_VS_ONE, 'private' => 1]);
        $this->submit()->assertStatus(404);
        DB::table('ladders')->where('id', $this->ladder->id)->update(['private' => 0]);

        DB::table('games')->where('id', $this->game->id)->update(['game_report_id' => null]);
        $this->submit()->assertStatus(404);

        $this->assertNothingStored();
    }

    public function test_the_sixth_report_of_the_day_is_refused_across_linked_accounts_but_follow_ups_work(): void
    {
        $duplicate = $this->makeUser('alice2');
        $this->link($this->users['alice'], $duplicate);
        $games = [$this->game];
        for ($i = 0; $i < 5; $i++)
        {
            $games[] = $this->makeGame(['alice', 'bob']);
        }

        for ($i = 0; $i < 5; $i++)
        {
            $this->submit($i % 2 ? $duplicate : $this->users['alice'], game: $games[$i])->assertStatus(201);
        }

        $response = $this->submit($duplicate, game: $games[5])->assertStatus(429);
        $this->assertStringContainsString('daily limit of 5', $response->json('message'));
        $this->assertSame(5, MatchReport::count());

        $this->actingAs($this->users['alice'])
            ->postJson("/match-reports/{$games[0]->id}/messages", ['message' => 'and more'])
            ->assertStatus(201);

        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        $this->submit(game: $games[5])->assertStatus(201);
    }

    public function test_reports_are_saved_when_no_webhook_is_configured(): void
    {
        $this->submit()->assertStatus(201);

        $this->assertSame('pending', MatchReportMessage::sole()->status());
        Http::assertNothingSent();
    }

    public function test_a_guest_cannot_submit(): void
    {
        $this->postJson("/match-reports/{$this->game->id}", $this->newReportBody())->assertStatus(401);

        $this->assertNothingStored();
    }
}
