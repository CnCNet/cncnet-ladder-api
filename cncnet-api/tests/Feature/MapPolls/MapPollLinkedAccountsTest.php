<?php

namespace Tests\Feature\MapPolls;

use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Models\User;
use App\Services\MapPolls\MapPollService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollLinkedAccountsTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    private MapPoll $poll;
    private User $first;
    private User $second;
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->freezeSecond();
        $this->first = $this->makeVoter('alice');
        $this->second = $this->makeVoter('alice2');
        $this->poll = $this->openPoll();
        $this->ids = $this->mapIds($this->poll);
    }

    private function vote(User $user, array $likes, ?string $comment = null)
    {
        return $this->actingAs($user)->post("/map-polls/{$this->poll->id}", ['likes' => $likes, 'comment' => $comment])
            ->assertSessionHas('success');
    }

    private function likesOf(MapPollBallot $ballot): array
    {
        return $ballot->votes()->where('is_like', true)->pluck('map_poll_map_id')->all();
    }

    public function test_a_linked_account_sees_and_edits_the_same_ballot(): void
    {
        $this->link($this->first, $this->second);
        $this->vote($this->first, [$this->ids[0]], 'from the first account');

        $this->actingAs($this->second)->get("/map-polls/{$this->poll->id}")
            ->assertSee('from the first account')
            ->assertSee('Save changes');
        $this->vote($this->second, [$this->ids[1]]);

        $this->assertSame([$this->ids[1]], $this->likesOf(MapPollBallot::sole()));
    }

    public function test_saving_locks_the_account_group_before_reading_its_ballots(): void
    {
        $this->link($this->first, $this->second);

        DB::enableQueryLog();
        app(MapPollService::class)->saveBallot($this->poll, $this->second, [$this->ids[0]], [], null);
        $queries = collect(DB::getQueryLog())->pluck('query')->values();
        DB::disableQueryLog();

        $lock = $queries->search(fn ($q) => str_contains($q, 'from `users`') && str_contains($q, 'for update'));
        $ballots = $queries->search(fn ($q) => str_contains($q, 'from `map_poll_ballots`'));

        $this->assertSame(0, $lock);
        $this->assertGreaterThan($lock, $ballots);
    }

    public function test_the_database_refuses_a_second_ballot_for_the_same_primary_account(): void
    {
        $this->storeBallot($this->poll, $this->first);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->storeBallot($this->poll, $this->first);
    }

    public function test_ballots_cast_before_linking_are_merged_by_the_next_save(): void
    {
        $this->vote($this->first, [$this->ids[0]], 'first');
        $this->travel(1)->minutes();
        $this->vote($this->second, [$this->ids[1]], 'second');
        $this->link($this->first, $this->second);

        $this->assertSame('second', app(MapPollService::class)->ballotFor($this->poll, $this->first)->comment);

        $this->travel(1)->minutes();
        $this->vote($this->first, [$this->ids[2]]);

        $ballot = MapPollBallot::sole();
        $this->assertSame([$this->ids[2]], $this->likesOf($ballot));
        $this->assertSame($this->first->id, $ballot->primary_user_id);
        $this->assertSame(1, DB::table('map_poll_votes')->count());
    }

    public function test_the_ballot_is_still_found_after_the_primary_account_changes(): void
    {
        $this->link($this->first, $this->second);
        $this->vote($this->second, [$this->ids[0]]);
        $this->link($this->second, $this->first);

        $this->vote($this->first, [$this->ids[1]]);

        $ballot = MapPollBallot::sole();
        $this->assertSame($this->second->id, $ballot->primary_user_id);
        $this->assertSame([$this->ids[1]], $this->likesOf($ballot));
    }

    public function test_after_unlinking_both_accounts_save_their_own_ballot(): void
    {
        $this->link($this->first, $this->second);
        $this->vote($this->second, [$this->ids[0]]);
        $this->unlink($this->first, $this->second);

        $this->vote($this->second, [$this->ids[1]]);
        $this->vote($this->first, [$this->ids[2]]);

        $this->assertSame(2, MapPollBallot::count());
        $service = app(MapPollService::class);
        $this->assertSame([$this->ids[2]], $this->likesOf($service->ballotFor($this->poll, $this->first)));
        $this->assertSame([$this->ids[1]], $this->likesOf($service->ballotFor($this->poll, $this->second)));
    }
}
