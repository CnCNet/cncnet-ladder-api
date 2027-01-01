<?php

namespace Tests\Feature\MapPolls;

use App\Models\Ban;
use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Models\User;
use App\Services\MapPolls\MapPollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollEligibilityTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    private const BANNED = 'This account cannot vote in polls.';
    private const SAVED = 'Your votes are saved.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->travelTo('2027-03-15 12:00:00');
    }

    private function vote(MapPoll $poll, User $user)
    {
        return $this->actingAs($user)->post("/map-polls/{$poll->id}", ['likes' => [$this->mapIds($poll)[0]]]);
    }

    private function assertRefused(MapPoll $poll, User $user, string $reason): void
    {
        $this->actingAs($user)->get("/map-polls/{$poll->id}")
            ->assertOk()
            ->assertSee($reason)
            ->assertDontSee('data-map-poll', false)
            ->assertDontSee('likes[]', false);

        $this->vote($poll, $user)->assertSessionHas('error', $reason);
        $this->assertSame(0, MapPollBallot::count());
    }

    private function assertAccepted(MapPoll $poll, User $user): void
    {
        $this->vote($poll, $user)->assertSessionHas('success');
        $this->assertNull(app(MapPollService::class)->refusalReason($poll, $user));
    }

    private function needsGames(int $have): string
    {
        return "You need 5 games on this ladder in this month and last month combined to vote. You have {$have}.";
    }

    public function test_an_unverified_user_cannot_vote(): void
    {
        $poll = $this->openPoll();
        $user = $this->makeVoter('alice');
        DB::table('users')->where('id', $user->id)->update(['email_verified' => 0]);

        $this->assertRefused($poll, $user->fresh(), 'Verify your email address to vote.');
    }

    public function test_an_active_ban_on_the_account_or_a_linked_one_refuses_with_one_wording(): void
    {
        $poll = $this->openPoll();
        $banned = $this->makeVoter('alice');
        $this->ban($banned, now()->addDay());
        $linked = $this->makeVoter('bob');
        $duplicate = $this->makeUser('bob2');
        $this->link($linked, $duplicate);
        $this->ban($duplicate, now()->addDay());
        $shadow = $this->makeVoter('carol');
        $this->ban($shadow, now()->addDay(), Ban::BAN_SHADOW);

        foreach ([$banned, $linked, $shadow] as $user)
        {
            $this->assertRefused($poll, $user, self::BANNED);
        }
    }

    public function test_a_user_whose_ban_has_expired_can_vote(): void
    {
        $user = $this->makeVoter('alice');
        $this->ban($user, now()->subDay());

        $this->assertAccepted($this->openPoll(), $user);
    }

    public function test_four_games_are_refused_with_the_count_and_five_are_accepted(): void
    {
        $poll = $this->openPoll();
        $user = $this->makeVoter('alice', 4);

        $this->assertRefused($poll, $user, $this->needsGames(4));

        $this->addGames($user, 1);
        $this->assertAccepted($poll, $user);
    }

    public function test_games_add_up_over_two_months_and_linked_accounts(): void
    {
        $poll = $this->openPoll();
        $first = $this->makeUser('alice');
        $second = $this->makeUser('alice2');
        $this->link($first, $second);
        $this->addGames($first, 3, monthsAgo: 1);
        $this->addGames($second, 2);

        $this->assertAccepted($poll, $first);
        $this->assertAccepted($poll, $second);
    }

    public function test_a_game_shared_by_two_linked_accounts_counts_once(): void
    {
        $poll = $this->openPoll();
        $first = $this->makeVoter('alice', 4);
        $second = $this->makeUser('alice2');
        $this->link($first, $second);
        $gameId = DB::table('games')->min('id');
        $reportId = DB::table('games')->where('id', $gameId)->value('game_report_id');
        $this->insertPlayerReport($gameId, $reportId, $this->playerFor($second)->id);

        $this->assertRefused($poll, $first, $this->needsGames(4));
    }

    public function test_old_spectated_other_ladder_and_unranked_results_do_not_count(): void
    {
        $poll = $this->openPoll();
        $other = $this->makePollLadder('o', 'Other ladder');
        $user = $this->makeUser('alice');
        $this->addGames($user, 5, monthsAgo: 2);
        $this->addGames($user, 5, $other);
        $this->addGames($user, 5, spectator: true);
        $this->addGames($user, 5, best: false);
        $this->addGames($user, 5, valid: false);

        $this->assertRefused($poll, $user, $this->needsGames(0));
    }

    public function test_the_previous_month_is_right_on_the_31st(): void
    {
        $this->travelTo('2027-03-31 12:00:00');
        $poll = $this->openPoll();
        $user = $this->makeUser('alice');
        $this->addGames($user, 5, monthsAgo: 1);

        $this->assertSame('2027-02-01', $this->historyFor($this->ladder, 1)->starts->format('Y-m-d'));
        $this->assertAccepted($poll, $user);
    }

    public function test_a_private_ladders_poll_is_hidden_from_users_who_may_not_view_it(): void
    {
        DB::table('ladders')->where('id', $this->ladder->id)->update(['private' => true]);
        $poll = $this->openPoll();
        $outsider = $this->makeVoter('alice');
        $tester = $this->makeStaff('tess', ['tester' => true]);
        $this->addGames($tester, 5);

        $this->actingAs($outsider)->get("/map-polls/{$poll->id}")->assertNotFound();
        $this->vote($poll, $outsider)->assertNotFound();
        $this->assertSame(0, MapPollBallot::count());

        $this->actingAs($tester)->get("/map-polls/{$poll->id}")->assertOk();
        $this->assertAccepted($poll, $tester);
    }
}
