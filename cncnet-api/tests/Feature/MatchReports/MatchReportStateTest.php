<?php

namespace Tests\Feature\MatchReports;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MatchReportStateTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMatch();
    }

    private function state(?string $name = 'alice'): TestResponse
    {
        if ($name !== null)
        {
            $this->actingAs($this->users[$name]->fresh());
        }

        return $this->getJson("/match-reports/{$this->game->id}/state");
    }

    private function assertNotStored(TestResponse $response): void
    {
        $header = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $header);
        $this->assertStringContainsString('private', $header);
        $this->assertStringNotContainsString('public', $header);
    }

    public function test_a_guest_gets_only_a_login_link(): void
    {
        $this->state(null)->assertOk()->assertExactJson([
            'authenticated' => false,
            'login_url' => route('match-reports.login', $this->game->id),
        ]);
    }

    public function test_the_login_link_returns_to_the_game_page_after_signing_in(): void
    {
        $loginLink = route('match-reports.login', $this->game->id);
        $this->get($loginLink)->assertRedirect(route('login'));

        $this->post('/auth/login', ['email' => 'alice@test.com', 'password' => 'alice'])->assertRedirect($loginLink);

        $this->get($loginLink)->assertRedirect(route('ladder.game', [$this->history->short, 'tl', $this->game->id]));
    }

    public function test_state_before_and_after_reporting(): void
    {
        $this->state()->assertOk()
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('can_submit', true)
            ->assertJsonPath('reason', null)
            ->assertJsonPath('report', null)
            ->assertJsonStructure(['csrf_token']);

        $this->makeReport($this->users['alice'], ['is_anonymous' => true]);

        $this->state()->assertJsonPath('report', ['tag' => 'Griefing', 'is_anonymous' => true, 'messages_left' => 9, 'discord_url' => null])
            ->assertJsonPath('can_submit', true);
    }

    public function test_a_report_by_a_linked_account_counts_as_reported(): void
    {
        $this->makeReport($this->users['alice']);
        $this->link($this->users['alice'], $this->users['bob']);

        $this->state('bob')->assertJsonPath('report.tag', 'Griefing');
    }

    public function test_the_discord_link_shows_only_to_the_reporter_once_their_own_report_is_posted(): void
    {
        config(['services.discord_match_reports.server_id' => '42']);
        $mine = $this->makeReport($this->users['alice'], ['is_anonymous' => true]);
        $this->makeReport($this->users['bob'])->messages()->update(['posted_at' => now()]);
        DB::table('match_report_threads')->update(['discord_thread_id' => '99']);

        $this->state('bob')->assertJsonPath('report.discord_url', 'https://discord.com/channels/42/99');
        $this->state()->assertJsonPath('report.discord_url', null);

        $mine->messages()->update(['posted_at' => now()]);
        $this->state()->assertJsonPath('report.discord_url', 'https://discord.com/channels/42/99');

        config(['services.discord_match_reports.server_id' => null]);
        $this->state()->assertJsonPath('report.discord_url', null);
    }

    public function test_each_refusal_reason_is_shown(): void
    {
        DB::table('users')->where('id', $this->users['alice']->id)->update(['email_verified' => 0]);
        $this->assertStringContainsString('Verify your email', $this->state()->assertJsonPath('can_submit', false)->json('reason'));
        DB::table('users')->where('id', $this->users['alice']->id)->update(['email_verified' => 1]);

        $ban = $this->ban($this->users['alice'], now()->addDay());
        $this->state()->assertJsonPath('can_submit', false)->assertJsonPath('reason', 'This account cannot submit match reports.');
        $ban->delete();

        DB::table('games')->where('id', $this->game->id)->update(['created_at' => now()->subDays(15)]);
        $this->assertStringContainsString('too old', $this->state()->assertJsonPath('can_submit', false)->json('reason'));
        DB::table('games')->where('id', $this->game->id)->update(['created_at' => now()]);

        for ($i = 0; $i < 5; $i++)
        {
            $this->makeReport($this->users['alice'], game: $this->makeGame(['alice', 'bob']));
        }
        $this->assertStringContainsString('daily limit', $this->state()->assertJsonPath('can_submit', false)->json('reason'));

        $report = $this->makeReport($this->users['alice']);
        for ($i = 0; $i < 9; $i++)
        {
            $this->makeFollowUp($report);
        }
        $this->assertStringContainsString('10 messages', $this->state()->assertJsonPath('can_submit', false)->json('reason'));
    }

    public function test_players_leave_out_spectators_and_survive_a_wash(): void
    {
        $this->users['olga'] = $this->makeUser('olga');
        $this->players['olga'] = $this->makePlayerForLadder('olga', $this->ladder, $this->users['olga']);
        $this->game = $this->makeGame(['alice', 'bob'], ['olga']);

        $expected = [
            ['id' => $this->players['alice']->id, 'username' => 'alice'],
            ['id' => $this->players['bob']->id, 'username' => 'bob'],
        ];
        $this->state()->assertJsonPath('players', $expected);

        $washId = $this->insertGameReport($this->game, $this->players['alice']->id);
        DB::table('games')->where('id', $this->game->id)->update(['game_report_id' => $washId]);

        $this->state()->assertJsonPath('players', $expected);
    }

    public function test_an_unreportable_match_has_no_state_for_a_signed_in_user(): void
    {
        $this->setSwitch(false);

        $this->state()->assertNotFound();
    }

    public function test_another_user_cannot_tell_that_a_report_exists(): void
    {
        $before = $this->state('bob')->json();
        $this->makeReport($this->users['alice'], ['is_anonymous' => true]);
        $after = $this->state('bob')->json();

        unset($before['csrf_token'], $after['csrf_token']);
        $this->assertSame($before, $after);
    }

    public function test_state_and_submission_responses_are_never_cached(): void
    {
        $url = "/match-reports/{$this->game->id}";

        $this->assertNotStored($this->state(null));
        $this->assertNotStored($this->postJson($url, [])->assertStatus(401));
        $this->assertNotStored($this->state());
        $this->assertNotStored($this->postJson($url, [])->assertStatus(422));
        $this->assertNotStored($this->postJson($url, $this->newReportBody())->assertStatus(201));
        $this->assertNotStored($this->postJson($url, $this->newReportBody())->assertStatus(409));
        $this->assertNotStored($this->postJson("$url/messages", ['message' => 'x'])->assertStatus(201));
        $this->setSwitch(false);
        $this->assertNotStored($this->state()->assertNotFound());
    }
}
