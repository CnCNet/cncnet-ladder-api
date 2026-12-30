<?php

namespace Tests\Feature\MatchReports;

use App\Http\Services\LadderService;
use App\Models\MatchReportMessage;
use App\Models\User;
use App\Services\MatchReports\MatchReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MatchReportWashNoteTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    private User $mod;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMatch();
        $this->mod = $this->makeMod('mod');
        // A processed game has player caches, which washing adjusts.
        app(LadderService::class)->updateCache($this->game->report()->first());
        Http::fake(['*' => Http::response(['channel_id' => '900'])]);
    }

    private function moderate(string $action, array $data = []): void
    {
        $this->actingAs($this->mod)
            ->from('/')
            ->post("/admin/moderate/{$this->ladder->id}/games/{$action}", ['game_id' => $this->game->id] + $data)
            ->assertRedirect('/');
    }

    private function washNotes(): int
    {
        return MatchReportMessage::where('kind', MatchReportMessage::KIND_WASHED)->count();
    }

    private function assertGameIsWashed(): void
    {
        $reportId = DB::table('games')->where('id', $this->game->id)->value('game_report_id');
        $this->assertSame(0, DB::table('player_game_reports')->where('game_report_id', $reportId)->count());
    }

    private function deliver(): void
    {
        $this->configureWebhook();
        $this->artisan('match-reports:deliver')->assertSuccessful();
    }

    public function test_washing_a_reported_match_posts_a_note_after_the_pending_messages(): void
    {
        $this->makeReport($this->users['alice']);

        $this->moderate('wash');
        $this->assertSame(1, $this->washNotes());

        $this->deliver();
        $sent = Http::recorded()->values();
        $this->assertCount(2, $sent);
        $this->assertSame('✅ Game washed', $sent[1][0]['content']);
        $this->assertStringContainsString('thread_id=900', $sent[1][0]->url());
        $this->assertArrayNotHasKey('embeds', $sent[1][0]->data());
    }

    public function test_switching_to_an_existing_washed_result_posts_a_note(): void
    {
        $this->makeReport($this->users['alice']);
        $washId = $this->insertGameReport($this->game, $this->players['alice']->id, false);

        $this->moderate('switch', ['game_report_id' => $washId]);

        $this->assertGameIsWashed();
        $this->assertSame(1, $this->washNotes());
        $this->deliver();
        $this->assertSame('delivered', MatchReportMessage::where('kind', 'washed')->sole()->status());
    }

    public function test_switching_between_results_with_players_queues_nothing(): void
    {
        $this->makeReport($this->users['alice']);
        $otherId = $this->insertGameReport($this->game, $this->players['bob']->id, false);
        $row = (array) DB::table('player_game_reports')->where('game_report_id', $this->game->game_report_id)->first();
        unset($row['id']);
        DB::table('player_game_reports')->insert(array_merge($row, ['game_report_id' => $otherId]));

        $this->moderate('switch', ['game_report_id' => $otherId]);

        $this->assertSame(0, $this->washNotes());
    }

    public function test_washing_an_unreported_match_queues_nothing(): void
    {
        $this->moderate('wash');

        $this->assertGameIsWashed();
        $this->assertSame(0, MatchReportMessage::count());
    }

    public function test_a_note_for_a_match_without_a_thread_is_marked_failed_and_creates_none(): void
    {
        $this->makeReport($this->users['alice']);
        MatchReportMessage::query()->update(['failed_at' => now()]);
        $this->moderate('wash');

        $this->deliver();

        Http::assertNothingSent();
        $note = MatchReportMessage::where('kind', 'washed')->sole();
        $this->assertSame('failed', $note->status());
        $this->assertSame('No Discord thread', $note->last_error);
    }

    public function test_a_failure_while_queueing_does_not_stop_the_wash(): void
    {
        $this->makeReport($this->users['alice']);
        $this->mock(MatchReportService::class)->shouldReceive('recordWash')->twice()->andThrow(new \RuntimeException('boom'));
        $originalId = $this->game->game_report_id;

        $this->moderate('wash');
        $this->assertGameIsWashed();

        $washId = DB::table('games')->where('id', $this->game->id)->value('game_report_id');
        $this->moderate('switch', ['game_report_id' => $originalId]);
        $this->moderate('switch', ['game_report_id' => $washId]);
        $this->assertGameIsWashed();
    }
}
