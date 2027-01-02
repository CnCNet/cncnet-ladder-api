<?php

namespace Tests\Feature\UpsetAlerts;

use App\Http\Services\AdminService;
use App\Http\Services\LadderService;
use App\Models\Game;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeleteUpsetAlertsTest extends TestCase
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

    private function postedGame(): Game
    {
        $game = $this->makeUpsetGame();
        $this->deliver();

        return $game;
    }

    /** Replaces the counting report with one that is no longer an upset. */
    private function overturn(Game $game): void
    {
        $this->addReport($game, ['points' => [60, 60, -50, -50]]);
    }

    public function test_an_admin_wash_deletes_the_message(): void
    {
        $game = $this->postedGame();
        $this->travel(23)->hours();
        // Gives the wash standings to undo.
        app(LadderService::class)->updateCache($game->report);

        app(AdminService::class)->doWashGame($game->id, 'admin');
        $this->travel(5)->minutes();
        $this->deliver();

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === self::WEBHOOK_URL . '/messages/101');
        $this->assertNotNull($this->alertFor($game)->message_deleted_at);
    }

    public function test_a_changed_counting_report_deletes_the_message_once(): void
    {
        $game = $this->postedGame();
        $this->overturn($game);

        $this->travel(1)->minutes();
        $this->deliver();
        $this->deliver();

        $this->assertSame(['POST', 'DELETE'], $this->methods());
    }

    public function test_nothing_is_deleted_while_the_game_still_qualifies(): void
    {
        $this->postedGame();

        $this->travel(1)->hours();
        $this->deliver();

        $this->assertSame(['POST'], $this->methods());
    }

    public function test_a_game_overturned_after_a_day_keeps_its_message(): void
    {
        $game = $this->postedGame();
        $this->travel(25)->hours();

        $this->overturn($game);
        $this->travel(2)->minutes();
        $this->deliver();

        $this->assertSame(['POST'], $this->methods());
    }

    public function test_a_change_under_a_minute_old_is_decided_later(): void
    {
        $game = $this->postedGame();
        $this->overturn($game);

        $this->travel(30)->seconds();
        $this->deliver();
        $this->assertSame(['POST'], $this->methods());

        $this->travel(1)->minutes();
        $this->deliver();
        $this->assertSame(['POST', 'DELETE'], $this->methods());
    }

    public function test_a_message_already_removed_in_discord_counts_as_deleted(): void
    {
        $game = $this->postedGame();
        $this->overturn($game);
        $this->responses = [Http::response(['code' => 10008], 404)];

        $this->travel(1)->minutes();
        $this->deliver();

        $alert = $this->alertFor($game);
        $this->assertNotNull($alert->message_deleted_at);
        $this->assertNull($alert->last_error);
        $this->assertNull($alert->next_attempt_at);
        $this->assertSame(0, $alert->attempts);
    }

    public static function temporaryFailures(): array
    {
        return [
            'unknown webhook' => [404, 10015],
            'server error' => [500, 0],
            'timeout' => ['timeout'],
        ];
    }

    #[DataProvider('temporaryFailures')]
    public function test_a_failed_deletion_is_retried_past_the_first_day(int|string $status, int $code = 0): void
    {
        $game = $this->postedGame();
        $this->travel(24 * 60 - 1)->minutes();
        $this->addReport($game, ['points' => [60, 60, -50, -50], 'age' => 120]);
        $this->responses = [$status === 'timeout' ? $this->connectionFailure(250) : Http::response(['code' => $code], $status)];

        $this->deliver();
        $this->assertNull($this->alertFor($game)->failed_at);

        $this->travel(5)->minutes();
        $this->deliver();

        $this->assertSame(['POST', 'DELETE', 'DELETE'], $this->methods());
        $this->assertNotNull($this->alertFor($game)->message_deleted_at);
    }

    public function test_a_deletion_still_failing_two_days_after_posting_is_given_up(): void
    {
        $game = $this->postedGame();
        $this->overturn($game);
        $this->responses = [Http::response('', 500), Http::response('', 500)];
        $this->travel(1)->minutes();
        $this->deliver();

        $this->travel(48)->hours();
        $this->deliver();
        $this->travel(2)->hours();
        $this->deliver();

        $this->assertSame(['POST', 'DELETE', 'DELETE'], $this->methods());
        $alert = $this->alertFor($game);
        $this->assertNotNull($alert->failed_at);
        $this->assertNotNull($alert->posted_at);
        $this->assertNull($alert->message_deleted_at);
    }

    public function test_a_rate_limit_pauses_deletions(): void
    {
        $first = $this->postedGame();
        $second = $this->postedGame();
        $this->overturn($first);
        $this->overturn($second);
        $this->responses = [Http::response(['retry_after' => 90], 429)];
        $this->travel(1)->minutes();

        $this->deliver();
        $this->travel(89)->seconds();
        $this->deliver();
        $this->assertSame(['POST', 'POST', 'DELETE'], $this->methods());
        $this->assertSame(0, $this->alertFor($first)->attempts);

        $this->travel(2)->seconds();
        $this->deliver();
        $this->assertSame(['POST', 'POST', 'DELETE', 'DELETE', 'DELETE'], $this->methods());
    }

    public function test_a_reset_while_deleting_stops_the_run_and_is_retried(): void
    {
        $first = $this->postedGame();
        $second = $this->postedGame();
        $this->overturn($first);
        $this->overturn($second);
        $this->responses = [$this->connectionReset(250)];
        $this->travel(1)->minutes();

        $this->deliver();

        $this->assertSame(['POST', 'POST', 'DELETE'], $this->attempted);
        $this->assertSame(1, $this->alertFor($first)->attempts);

        $this->travel(1)->minutes();
        $this->deliver();

        $this->assertNotNull($this->alertFor($first)->message_deleted_at);
        $this->assertNotNull($this->alertFor($second)->message_deleted_at);
    }

    public function test_a_post_without_a_message_id_cannot_be_deleted(): void
    {
        $this->responses = [Http::response('', 204)];
        $game = $this->postedGame();
        $this->overturn($game);

        $this->travel(1)->minutes();
        $this->deliver();

        $this->assertSame(['POST'], $this->methods());
        $this->assertSame('No Discord message ID', $this->alertFor($game)->last_error);
    }

    public function test_a_game_that_qualifies_again_after_deletion_is_not_reposted(): void
    {
        $game = $this->postedGame();
        $this->overturn($game);
        $this->travel(1)->minutes();
        $this->deliver();

        $this->addReport($game);
        $this->travel(2)->minutes();
        $this->deliver();

        $this->assertSame(['POST', 'DELETE'], $this->methods());
    }

    public function test_rechecking_posted_upsets_uses_a_fixed_number_of_queries(): void
    {
        $count = function (): int
        {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->deliver();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->postedGame();
        $this->postedGame();
        $two = $count();

        for ($i = 0; $i < 4; $i++)
        {
            $this->postedGame();
        }

        $this->assertSame($two, $count());
        $this->assertCount(6, $this->methods());
    }
}
