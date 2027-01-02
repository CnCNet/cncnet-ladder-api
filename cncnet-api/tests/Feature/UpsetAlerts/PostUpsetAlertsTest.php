<?php

namespace Tests\Feature\UpsetAlerts;

use App\Models\UpsetAlert;
use App\Services\UpsetAlerts\DiscordUpsetFormatter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PostUpsetAlertsTest extends TestCase
{
    use RefreshDatabase;
    use UpsetAlertTestHelpers;
    use FakesDiscord;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->setUpUpsetLadder();
        $this->configureWebhook();
        $this->fakeDiscord();
    }

    public function test_an_upset_is_posted_once_and_its_message_id_stored(): void
    {
        $game = $this->makeUpsetGame();

        $this->deliver();
        $this->travel(1)->minutes();
        $this->deliver();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === self::WEBHOOK_URL . '?wait=true'
            && $request['embeds'][0]['title'] === '🚨 UPSET Alert!');

        $alert = $this->alertFor($game);
        $this->assertSame('101', $alert->discord_message_id);
        $this->assertNotNull($alert->posted_at);
        $this->assertNull($alert->failed_at);
        $this->assertNull($alert->last_error);
    }

    public function test_a_game_is_left_until_two_minutes_after_its_first_report(): void
    {
        $game = $this->makeUpsetGame(['age' => 119]);

        $this->deliver();

        Http::assertNothingSent();
        $this->assertNull($this->alertFor($game));

        $this->travel(1)->seconds();
        $this->deliver();

        Http::assertSentCount(1);
    }

    public function test_a_post_without_an_answer_is_never_sent_again(): void
    {
        $game = $this->makeUpsetGame();
        $this->responses = [$this->connectionFailure(250)];

        $this->deliver();
        $this->travel(2)->hours();
        $this->deliver();

        Http::assertSentCount(1);
        $alert = $this->alertFor($game);
        $this->assertNotNull($alert->failed_at);
        $this->assertNull($alert->posted_at);
    }

    public static function resetsAfterSending(): array
    {
        return [
            'part of the request went out' => [250],
            'no curl figures' => [null],
        ];
    }

    #[DataProvider('resetsAfterSending')]
    public function test_a_reset_after_sending_stops_the_run_and_is_never_sent_again(?int $requestSize): void
    {
        $first = $this->makeUpsetGame();
        $second = $this->makeUpsetGame();
        $this->responses = [$this->connectionReset($requestSize)];

        $this->deliver();

        $this->assertSame(['POST'], $this->attempted);
        $this->assertNotNull($this->alertFor($first)->failed_at);
        $this->assertNull($this->alertFor($second)->failed_at);
        $this->assertNull($this->alertFor($second)->posted_at);

        $this->travel(2)->hours();
        $this->deliver();

        $this->assertSame(['POST', 'POST'], $this->attempted);
        $this->assertNull($this->alertFor($first)->posted_at);
        $this->assertNotNull($this->alertFor($second)->posted_at);
    }

    public function test_a_reset_before_anything_was_sent_is_retried(): void
    {
        $first = $this->makeUpsetGame();
        $second = $this->makeUpsetGame();
        $this->responses = [$this->connectionReset(0)];

        $this->deliver();

        $this->assertSame(['POST'], $this->attempted);
        $this->assertNull($this->alertFor($first)->failed_at);
        $this->assertSame(1, $this->alertFor($first)->attempts);

        $this->travel(1)->minutes();
        $this->deliver();

        $this->assertNotNull($this->alertFor($first)->posted_at);
        $this->assertNotNull($this->alertFor($second)->posted_at);
    }

    public static function unusableWebhookUrls(): array
    {
        return [
            'no scheme' => ['discord.com/api/webhooks/1/token'],
            'no host' => ['https:///api/webhooks/1/token'],
            'not a web address' => ['ftp://discord.com/api/webhooks/1/token'],
        ];
    }

    #[DataProvider('unusableWebhookUrls')]
    public function test_upsets_wait_while_the_webhook_url_is_unusable(string $url): void
    {
        config(['services.discord_upsets.webhook_url' => $url]);
        $first = $this->makeUpsetGame();
        $second = $this->makeUpsetGame();

        $this->deliver();
        $this->travel(2)->hours();
        $this->deliver();

        Http::assertNothingSent();
        $this->assertNull($this->alertFor($first)->failed_at);
        $this->assertNull($this->alertFor($second)->failed_at);

        $this->configureWebhook();
        $this->deliver();

        $this->assertNotNull($this->alertFor($first)->posted_at);
        $this->assertNotNull($this->alertFor($second)->posted_at);
    }

    public static function temporaryFailures(): array
    {
        return [
            'refused connection' => ['refused'],
            'server error' => [500, 0],
            'unauthorized' => [401, 0],
            'invalid webhook token' => [403, 50027],
            'unknown webhook' => [404, 10015],
        ];
    }

    #[DataProvider('temporaryFailures')]
    public function test_a_temporary_failure_is_retried_after_a_delay(int|string $status, int $code = 0): void
    {
        $game = $this->makeUpsetGame();
        $this->responses = [$status === 'refused' ? $this->connectionFailure(0) : Http::response(['code' => $code], $status)];

        $this->deliver();

        $alert = $this->alertFor($game);
        $this->assertNull($alert->failed_at);
        $this->assertSame(1, $alert->attempts);
        $this->assertNotNull($alert->last_error);

        $this->travel(59)->seconds();
        $this->deliver();
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->deliver();
        Http::assertSentCount(2);

        $alert = $this->alertFor($game);
        $this->assertNotNull($alert->posted_at);
        $this->assertNull($alert->last_error);
        $this->assertSame(0, $alert->attempts);
    }

    public function test_the_retry_delay_grows_up_to_an_hour(): void
    {
        $game = $this->makeUpsetGame();
        $delays = [];
        for ($i = 0; $i < 9; $i++)
        {
            $this->responses = [Http::response('', 500)];
            $this->deliver();
            $next = $this->alertFor($game)->next_attempt_at;
            $delays[] = (int) now()->diffInMinutes($next);
            $this->travelTo($next);
        }

        $this->assertSame([1, 2, 4, 8, 16, 32, 60, 60, 60], $delays);
    }

    public function test_a_post_still_failing_a_day_after_recording_is_given_up(): void
    {
        $game = $this->makeUpsetGame();
        $this->responses = [Http::response('', 500), Http::response('', 500)];
        $this->deliver();

        $this->travel(24)->hours();
        $this->deliver();
        $this->travel(2)->hours();
        $this->deliver();

        Http::assertSentCount(2);
        $this->assertNotNull($this->alertFor($game)->failed_at);
    }

    public function test_a_rate_limit_pauses_sending_without_counting_an_attempt(): void
    {
        $first = $this->makeUpsetGame();
        $second = $this->makeUpsetGame();
        $this->responses = [Http::response(['retry_after' => 90], 429)];

        $this->deliver();

        Http::assertSentCount(1);
        $this->assertSame(0, $this->alertFor($first)->attempts);
        $this->assertNull($this->alertFor($first)->failed_at);

        $this->travel(89)->seconds();
        $this->deliver();
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->deliver();
        Http::assertSentCount(3);
        $this->assertNotNull($this->alertFor($first)->posted_at);
        $this->assertNotNull($this->alertFor($second)->posted_at);
    }

    public function test_a_refused_message_is_given_up_and_the_next_one_posted(): void
    {
        $first = $this->makeUpsetGame();
        $second = $this->makeUpsetGame();
        $this->responses = [Http::response(['code' => 50006], 400)];

        $this->deliver();

        $alert = $this->alertFor($first);
        $this->assertNotNull($alert->failed_at);
        $this->assertStringContainsString('HTTP 400', $alert->last_error);
        $this->assertNotNull($this->alertFor($second)->posted_at);
    }

    public function test_an_error_building_one_message_does_not_stop_the_next(): void
    {
        $first = $this->makeUpsetGame();
        $second = $this->makeUpsetGame();
        $this->mock(DiscordUpsetFormatter::class)->shouldReceive('payload')->andReturnUsing(
            fn ($game) => $game->id === $first->id ? throw new \RuntimeException('boom') : ['content' => 'x']
        );

        $this->deliver();

        Http::assertSentCount(1);
        $this->assertNotNull($this->alertFor($second)->posted_at);
        $alert = $this->alertFor($first);
        $this->assertNull($alert->failed_at);
        $this->assertSame(1, $alert->attempts);
        $this->assertNotNull($alert->next_attempt_at);
    }

    public function test_a_waiting_game_that_is_washed_is_never_sent(): void
    {
        $game = $this->makeUpsetGame();
        $this->responses = [Http::response('', 500)];
        $this->deliver();

        $this->addReport($game, ['names' => []]);
        $this->travel(2)->minutes();
        $this->deliver();

        Http::assertSentCount(1);
        $this->assertNull($this->alertFor($game));
    }

    public function test_a_waiting_game_with_a_fresh_change_is_left_for_a_later_run(): void
    {
        $game = $this->makeUpsetGame();
        $this->responses = [Http::response('', 500)];
        $this->deliver();

        $this->travel(2)->minutes();
        $this->addReport($game, ['names' => []]);
        $this->deliver();

        Http::assertSentCount(1);
        $this->assertNotNull($this->alertFor($game));
    }

    public function test_without_a_webhook_url_nothing_is_queried_stored_or_sent(): void
    {
        config(['services.discord_upsets' => ['webhook_url' => null]]);
        $game = $this->makeUpsetGame();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->deliver();

        $this->assertSame([], DB::getQueryLog());
        $this->assertNull($this->alertFor($game));
        Http::assertNothingSent();
    }

    public function test_switching_on_does_not_post_old_games(): void
    {
        foreach ([3660, 86400, 30 * 86400] as $age)
        {
            $this->makeUpsetGame(['age' => $age]);
        }

        $this->deliver();

        Http::assertNothingSent();
        $this->assertSame(0, UpsetAlert::count());
    }

    public function test_a_post_left_waiting_for_days_is_given_up(): void
    {
        $game = $this->makeUpsetGame();
        $this->responses = [Http::response('', 500)];
        $this->deliver();

        $this->travel(3)->days();
        $this->deliver();

        Http::assertSentCount(1);
        $alert = $this->alertFor($game);
        $this->assertNotNull($alert->failed_at);
        $this->assertSame('Too old to post', $alert->last_error);
    }

    public function test_at_most_twenty_five_requests_are_sent_per_run(): void
    {
        for ($i = 0; $i < 26; $i++)
        {
            $this->makeUpsetGame();
        }

        $this->deliver();
        Http::assertSentCount(25);

        $this->deliver();
        Http::assertSentCount(26);
    }

    public function test_no_request_is_started_after_forty_five_seconds(): void
    {
        $this->makeUpsetGame();
        $this->makeUpsetGame();
        $this->responses = [function ()
        {
            $this->travel(45)->seconds();

            return Http::response(['id' => '1'], 200);
        }];

        $this->deliver();

        Http::assertSentCount(1);
    }

    public function test_the_webhook_token_never_reaches_rows_logs_or_output(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged)
        {
            $logged[] = $event->message . json_encode($event->context);
        });
        $this->makeUpsetGame();
        $this->makeUpsetGame();
        $failures = [
            $this->connectionFailure(0),
            $this->connectionFailure(250),
            fn () => throw new \RuntimeException('failed for ' . self::WEBHOOK_URL),
        ];

        foreach ($failures as $i => $failure)
        {
            if ($i === 2)
            {
                $this->makeUpsetGame();
            }
            $this->responses = [$failure];
            $this->deliver();
            $this->assertStringNotContainsString(self::WEBHOOK_TOKEN, Artisan::output());
            $this->travel(2)->minutes();
        }

        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString(self::WEBHOOK_TOKEN, implode("\n", $logged));
        $this->assertStringNotContainsString(self::WEBHOOK_TOKEN, json_encode(DB::table('upset_alerts')->get()));
    }

    public function test_the_command_is_scheduled_every_minute_on_one_server_without_overlap(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'upset-alerts:deliver'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
