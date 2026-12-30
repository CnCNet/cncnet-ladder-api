<?php

namespace Tests\Feature\MatchReports;

use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\MatchReportThread;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DeliverMatchReportsTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    /** Responses still to be returned, in order; once empty every request succeeds. */
    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMatch();
        $this->configureWebhook();

        Http::fake(function (Request $request)
        {
            $next = array_shift($this->responses);
            if ($next instanceof \Closure)
            {
                return $next();
            }

            return $next ?? Http::response(['id' => '1', 'channel_id' => '900'], 200);
        });
    }

    private function deliver(): void
    {
        $this->artisan('match-reports:deliver')->assertSuccessful();
    }

    /** @return array<int, array{query: array, body: array}> */
    private function sent(): array
    {
        return Http::recorded()->map(function ($pair)
        {
            parse_str(parse_url($pair[0]->url(), PHP_URL_QUERY) ?? '', $query);

            return ['query' => $query, 'body' => $pair[0]->data()];
        })->all();
    }

    /** Which of the fake message bodies were sent, in order. */
    private function sentBodies(): array
    {
        return array_map(fn ($r) => $r['body']['content'], $this->sent());
    }

    private function message(string $body): MatchReportMessage
    {
        return MatchReportMessage::all()->firstWhere('body', $body);
    }

    public function test_the_first_message_opens_the_thread_and_later_ones_reply_to_it(): void
    {
        $report = $this->makeReport($this->users['alice'], [], 'first');
        $this->makeFollowUp($report, 'second');

        $this->deliver();

        [$first, $second] = $this->sent();
        $this->assertSame(['wait' => 'true'], $first['query']);
        $this->assertSame('bob - Griefing', $first['body']['thread_name']);
        $this->assertSame(['wait' => 'true', 'thread_id' => '900'], $second['query']);
        $this->assertArrayNotHasKey('thread_name', $second['body']);
        $this->assertSame('900', MatchReportThread::sole()->discord_thread_id);
        $this->assertSame(0, MatchReportMessage::pending()->count());
    }

    public function test_two_users_reports_saved_together_create_one_thread(): void
    {
        $this->makeReport($this->users['alice'], [], 'from alice');
        $this->makeReport($this->users['bob'], [], 'from bob');

        $this->deliver();

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertArrayHasKey('thread_name', $sent[0]['body']);
        $this->assertArrayNotHasKey('thread_name', $sent[1]['body']);
        $this->assertSame('900', $sent[1]['query']['thread_id']);
    }

    public function test_server_errors_and_connection_failures_are_retried_after_a_delay(): void
    {
        $this->makeReport($this->users['alice'], [], 'first');
        $this->responses = [
            Http::response('oops', 500),
            fn () => throw new ConnectionException('down'),
        ];

        $this->deliver();
        $message = $this->message('first');
        $this->assertSame(1, $message->attempts);
        $this->assertSame('pending', $message->status());
        $this->assertSame('Discord server error (HTTP 500)', $message->last_error);

        $this->deliver();
        Http::assertSentCount(1);

        $this->travel(2)->minutes();
        $this->deliver();
        $this->assertSame(2, $this->message('first')->attempts);
        $this->assertSame('Could not connect to Discord', $this->message('first')->last_error);

        $this->travel(3)->minutes();
        $this->deliver();
        $this->assertSame('delivered', $this->message('first')->status());
        $this->assertNull($this->message('first')->last_error);
    }

    public function test_a_rate_limit_stops_the_run_and_pauses_sending_without_counting_an_attempt(): void
    {
        $this->makeReport($this->users['alice'], [], 'first');
        $this->makeReport($this->users['alice'], [], 'other match', game: $this->makeGame(['alice', 'bob']));
        $this->responses = [Http::response(['retry_after' => 90], 429)];

        $this->deliver();
        Http::assertSentCount(1);
        $this->assertSame(0, $this->message('first')->attempts);

        $this->travel(89)->seconds();
        $this->deliver();
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->deliver();
        Http::assertSentCount(3);
        $this->assertSame(0, MatchReportMessage::pending()->count());
    }

    public function test_after_a_partial_failure_only_the_undelivered_messages_are_sent_in_order(): void
    {
        $report = $this->makeReport($this->users['alice'], [], 'first');
        $this->makeFollowUp($report, 'second');
        $this->makeFollowUp($report, 'third');
        $this->responses = [Http::response(['channel_id' => '900']), Http::response('', 500)];

        $this->deliver();
        // The third waits behind the second.
        $this->deliver();
        $this->assertSame(['first', '**alice:** second'], $this->sentBodies());

        $this->travel(2)->minutes();
        $this->deliver();

        $this->assertSame(['first', '**alice:** second', '**alice:** second', '**alice:** third'], $this->sentBodies());
    }

    public function test_locked_and_deleted_threads_fail_for_good_and_other_matches_still_deliver(): void
    {
        $report = $this->makeReport($this->users['alice'], [], 'locked');
        MatchReportThread::where('game_id', $this->game->id)->update(['discord_thread_id' => '111']);
        $second = $this->makeGame(['alice', 'bob']);
        $this->makeReport($this->users['alice'], [], 'deleted', game: $second);
        MatchReportThread::where('game_id', $second->id)->update(['discord_thread_id' => '222']);
        $this->makeReport($this->users['alice'], [], 'fine', game: $this->makeGame(['alice', 'bob']));
        $this->responses = [
            Http::response(['code' => 160005], 403),
            Http::response(['code' => 10003], 404),
        ];

        $this->deliver();

        $this->assertSame('failed', $this->message('locked')->status());
        $this->assertStringContainsString('locked', $this->message('locked')->last_error);
        $this->assertSame('failed', $this->message('deleted')->status());
        $this->assertStringContainsString('no longer exists', $this->message('deleted')->last_error);
        $this->assertSame('delivered', $this->message('fine')->status());
        $this->assertSame('111', MatchReportThread::where('game_id', $this->game->id)->value('discord_thread_id'));

        $this->travel(2)->hours();
        $this->deliver();
        Http::assertSentCount(3);
    }

    public function test_the_thirtieth_failure_is_final(): void
    {
        $this->makeReport($this->users['alice'], [], 'first');
        MatchReportMessage::query()->update(['attempts' => 29]);
        $this->responses = [Http::response('', 502)];

        $this->deliver();

        $this->assertSame('failed', $this->message('first')->status());
        $this->assertSame(30, $this->message('first')->attempts);
    }

    public function test_an_invalid_webhook_keeps_messages_pending(): void
    {
        $this->makeReport($this->users['alice'], [], 'first');
        $this->responses = [
            Http::response(['code' => 0], 401),
            Http::response(['code' => 50027], 403),
            Http::response(['code' => 10015], 404),
        ];

        foreach ([1, 2, 3] as $attempt)
        {
            $this->deliver();
            $this->assertSame('pending', $this->message('first')->status());
            $this->assertSame($attempt, $this->message('first')->attempts);
            $this->travel(10)->minutes();
        }
    }

    public function test_at_most_twenty_five_messages_are_sent_per_run(): void
    {
        for ($i = 0; $i < 3; $i++)
        {
            $report = $this->makeReport($this->users['alice'], [], "report $i", game: $this->makeGame(['alice', 'bob']));
            for ($j = 0; $j < 9; $j++)
            {
                $this->makeFollowUp($report);
            }
        }

        $this->deliver();

        Http::assertSentCount(25);
        $this->assertSame(5, MatchReportMessage::pending()->count());
    }

    public function test_without_a_webhook_nothing_is_sent_or_changed(): void
    {
        config(['services.discord_match_reports.webhook_url' => null]);
        $this->makeReport($this->users['alice'], [], 'first');

        $this->deliver();

        Http::assertNothingSent();
        $this->assertSame('pending', $this->message('first')->status());
        $this->assertSame(0, $this->message('first')->attempts);
    }

    public function test_the_webhook_url_never_reaches_the_stored_error_logs_or_output(): void
    {
        Log::spy();
        $this->makeReport($this->users['alice'], [], 'first');
        $this->responses = [
            fn () => throw new ConnectionException('cURL error 28 for ' . self::WEBHOOK_URL),
            fn () => throw new \RuntimeException('boom at ' . self::WEBHOOK_URL),
        ];

        $logged = [];
        foreach ([1, 2] as $run)
        {
            Artisan::call('match-reports:deliver');
            $this->assertStringNotContainsString(self::WEBHOOK_TOKEN, Artisan::output());
            $this->assertStringNotContainsString(self::WEBHOOK_TOKEN, (string) $this->message('first')->last_error);
            $this->travel(5)->minutes();
        }

        Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context)
        {
            return !str_contains($message . json_encode($context), self::WEBHOOK_TOKEN)
                && $context['exception'] === \RuntimeException::class;
        });
        $this->assertSame('pending', $this->message('first')->status());
    }

    public function test_delivery_is_scheduled_every_minute_without_overlap_on_one_server(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'match-reports:deliver'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
