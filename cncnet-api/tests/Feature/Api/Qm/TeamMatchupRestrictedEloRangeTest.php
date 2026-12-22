<?php

namespace Tests\Feature\Api\Qm;

use App\Extensions\Qm\Matchup\TeamMatchupHandler;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\QmLadderRules;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use ReflectionMethod;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

/**
 * The restricted ELO range in TeamMatchupHandler: saved users and ratings, unsaved queue entries.
 * Unless a test says otherwise the range is 200 and all players have equal points.
 */
class TeamMatchupRestrictedEloRangeTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private Ladder $ladder;
    private QmLadderRules $rules;
    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ladder = Ladder::factory()->create();
        $this->ladder->ladder_type = Ladder::TWO_VS_TWO;
        $this->ladder->save();

        $this->rules = new QmLadderRules();
        $this->rules->max_points_difference = 400;
        $this->rules->points_per_second = 0.5;
        $this->rules->restricted_elo_range = 200;
        $this->rules->restricted_assumed_elo = 1100;
        $this->ladder->setRelation('qmLadderRules', $this->rules);
    }

    private function handler(): TeamMatchupHandler
    {
        return (new ReflectionClass(TeamMatchupHandler::class))->newInstanceWithoutConstructor();
    }

    private function rate(User $user, int $rating, ?int $ladderId = null, int $ratedGames = 10): void
    {
        DB::table('user_ratings')->insert([
            'user_id' => $user->id,
            'ladder_id' => $ladderId ?? $this->ladder->id,
            'rating' => $rating,
            'deviation' => 350,
            'elo_rank' => 0,
            'alltime_rank' => 0,
            'rated_games' => $ratedGames,
            'active' => true,
        ]);
    }

    /**
     * @param bool|null $flagged null = no user_settings row
     */
    private function entry(
        ?int $rating,
        ?bool $flagged = false,
        int $points = 0,
        int $waitSeconds = 0,
        bool $filterOff = false,
        ?User $user = null
    ): QmQueueEntry {
        $id = $this->nextId++;
        $user ??= $this->makeUser("u{$id}");

        if ($flagged !== null)
        {
            $this->makeSettings($user, ['allow_2v2_ladders' => !$flagged, 'disabledPointFilter' => $filterOff]);
        }
        if ($rating !== null)
        {
            $this->rate($user, $rating);
        }

        $player = new Player();
        $player->username = "Player{$id}";
        $player->setRelation('user', User::with('userSettings')->find($user->id));

        $qmPlayer = new QmMatchPlayer();
        $qmPlayer->is_observer = false;
        $qmPlayer->setRelation('player', $player);

        $history = new LadderHistory();
        $history->setRelation('ladder', $this->ladder);

        $created = Carbon::parse('2026-01-01 12:00:00');
        $entry = new QmQueueEntry();
        $entry->id = $id;
        $entry->points = $points;
        $entry->created_at = $created;
        $entry->updated_at = $created->copy()->addSeconds($waitSeconds);
        $entry->setRelation('qmPlayer', $qmPlayer);
        $entry->setRelation('ladderHistory', $history);

        return $entry;
    }

    private function filter(QmQueueEntry $current, array $opponents): array
    {
        $method = new ReflectionMethod(TeamMatchupHandler::class, 'filterOpponentsInRange');

        return $method->invoke($this->handler(), $current, collect($opponents), $this->rules)->pluck('id')->all();
    }

    private function groupValid(array $players): bool
    {
        $method = new ReflectionMethod(TeamMatchupHandler::class, 'allPlayersInRange');

        return $method->invoke($this->handler(), collect($players), $this->rules);
    }

    private function search(QmQueueEntry $current, array $opponents): array
    {
        return $this->handler()->getEntriesInPointRange2v2($current, collect($opponents))->pluck('id')->sort()->values()->all();
    }

    private function ratingQueries(): int
    {
        return collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'user_ratings'))->count();
    }

    public function test_opponent_at_the_range_passes_and_one_above_is_rejected(): void
    {
        $r = $this->entry(1100, true);
        $at = $this->entry(1300);
        $above = $this->entry(1301);

        $this->assertSame([$at->id], $this->filter($r, [$at, $above]));
    }

    private function flaggedWithGames(int $rating, int $ratedGames): QmQueueEntry
    {
        $user = $this->makeUser('few' . $this->nextId);
        $this->rate($user, $rating, null, $ratedGames);

        return $this->entry(null, true, user: $user);
    }

    public function test_unrated_restricted_player_counts_as_the_assumed_elo(): void
    {
        $at = $this->entry(1300);
        $above = $this->entry(1301);

        $this->assertSame([$at->id], $this->filter($this->entry(null, true), [$at, $above]));
    }

    public function test_high_rating_from_few_games_is_capped_until_enough_games(): void
    {
        $low = $this->entry(1250);
        $high = $this->entry(1640);

        $this->assertSame([$low->id], $this->filter($this->flaggedWithGames(1640, 9), [$low, $high]));
        $this->assertSame([$high->id], $this->filter($this->flaggedWithGames(1640, 10), [$low, $high]));
    }

    public function test_rating_below_the_assumed_elo_is_kept_with_few_games(): void
    {
        $at = $this->entry(1200);
        $above = $this->entry(1201);

        $this->assertSame([$at->id], $this->filter($this->flaggedWithGames(1000, 3), [$at, $above]));
    }

    public function test_unrated_unflagged_player_still_counts_as_the_default(): void
    {
        $this->assertCount(1, $this->filter($this->entry(1400, true), [$this->entry(null)]));
    }

    public function test_two_restricted_players_outside_range_are_rejected(): void
    {
        $this->assertFalse($this->groupValid([$this->entry(1100, true), $this->entry(1350, true)]));
    }

    public function test_group_in_range_is_found_from_either_players_search(): void
    {
        [$r, $a, $b, $c] = [$this->entry(1100, true), $this->entry(1250), $this->entry(1280), $this->entry(1290)];
        $all = [$r->id, $a->id, $b->id, $c->id];

        $this->assertSame($all, $this->search($r, [$a, $b, $c]));
        $this->assertSame($all, $this->search($a, [$r, $b, $c]));
    }

    public function test_unrestricted_search_rejects_group_with_out_of_range_restricted_pair(): void
    {
        [$r, $a, $b, $c] = [$this->entry(1100, true), $this->entry(1250), $this->entry(1280), $this->entry(1400)];

        $this->assertSame([], $this->search($a, [$r, $b, $c]));
    }

    public function test_wait_time_does_not_widen_the_range(): void
    {
        $r = $this->entry(1100, true, 0, 3600);
        $a = $this->entry(1301, false, 0, 3600);

        $this->assertSame([], $this->filter($r, [$a]));
        $this->assertFalse($this->groupValid([$r, $a]));
    }

    public function test_disabled_point_filter_does_not_bypass_the_range(): void
    {
        $r = $this->entry(1100, true, 0, 0, true);
        $a = $this->entry(1301, false, 0, 0, true);

        $this->assertSame([], $this->filter($r, [$a]));
        $this->assertFalse($this->groupValid([$r, $a]));
    }

    public function test_points_filter_still_applies_within_elo_range(): void
    {
        $r = $this->entry(1100, true, 0);
        $a = $this->entry(1150, false, 1000);

        $this->assertSame([], $this->filter($r, [$a]));
        $this->assertFalse($this->groupValid([$r, $a]));
    }

    public function test_group_without_restricted_players_ignores_elo(): void
    {
        [$a, $b, $c, $d] = [$this->entry(1000), $this->entry(1300), $this->entry(1600), $this->entry(1900)];

        $this->assertSame([$a->id, $b->id, $c->id, $d->id], $this->search($a, [$b, $c, $d]));
    }

    public function test_range_is_ignored_on_other_ladder_types(): void
    {
        $this->ladder->ladder_type = Ladder::ONE_VS_ONE;
        $r = $this->entry(1100, true);
        $a = $this->entry(1900);

        $this->assertSame([$a->id], $this->filter($r, [$a]));
        $this->assertTrue($this->groupValid([$r, $a]));
    }

    public function test_user_without_settings_is_not_restricted(): void
    {
        $a = $this->entry(1100, null);
        $b = $this->entry(1900);

        $this->assertSame([$b->id], $this->filter($a, [$b]));
        $this->assertTrue($this->groupValid([$a, $b]));
    }

    public function test_duplicate_account_uses_primary_rating(): void
    {
        $primary = $this->makeUser('primary');
        $this->rate($primary, 1500);
        $duplicate = $this->makeUser('duplicate', null, ['primary_user_id' => $primary->id]);

        $r = $this->entry(1100, true, 0, 0, false, $duplicate);
        $low = $this->entry(1150);
        $near = $this->entry(1450);

        $this->assertSame([$near->id], $this->filter($r, [$low, $near]));
    }

    public function test_rating_on_another_ladder_is_not_used(): void
    {
        $user = $this->makeUser('unrated');
        $this->rate($user, 1800, Ladder::factory()->create()->id);

        $r = $this->entry(null, true, 0, 0, false, $user);
        $at = $this->entry(1300);
        $above = $this->entry(1301);

        $this->assertSame([$at->id], $this->filter($r, [$at, $above]));
    }

    public function test_no_rating_queries_without_restricted_players(): void
    {
        [$a, $b, $c, $d] = [$this->entry(1000), $this->entry(1300), $this->entry(1600), $this->entry(1900)];

        DB::enableQueryLog();
        $this->search($a, [$b, $c, $d]);

        $this->assertSame(0, $this->ratingQueries());
    }

    public function test_each_rating_is_queried_once_per_run(): void
    {
        [$r, $a, $b, $c] = [$this->entry(1100, true), $this->entry(1250), $this->entry(1280), $this->entry(1290)];

        DB::enableQueryLog();
        $this->assertCount(4, $this->search($r, [$a, $b, $c]));

        $this->assertSame(4, $this->ratingQueries());
    }

    public function test_rejected_pair_is_logged_in_filter_and_group_check(): void
    {
        $r = $this->entry(1100, true);
        $a = $this->entry(1301);
        Log::spy();

        $this->filter($r, [$a]);
        $this->groupValid([$r, $a]);

        Log::shouldHaveReceived('debug')->withArgs(
            fn ($m) => str_contains($m, 'Player1') && str_contains($m, 'Player2') && str_contains($m, '201')
                && str_contains($m, '200') && str_contains($m, 'restricted ELO range')
        )->twice();
    }
}
