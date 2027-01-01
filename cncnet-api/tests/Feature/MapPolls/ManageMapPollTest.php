<?php

namespace Tests\Feature\MapPolls;

use App\Models\Ladder;
use App\Models\MapPoll;
use App\Models\MapPool;
use App\Models\QmMap;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ManageMapPollTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->admin = $this->makeAdmin('boss');
        $this->freezeSecond();
    }

    private function submit(array $body = [], ?Ladder $ladder = null, ?User $user = null)
    {
        $ladder ??= $this->ladder;

        return $this->actingAs($user ?? $this->admin)
            ->from("/admin/map-polls/{$ladder->id}")
            ->post("/admin/map-polls/{$ladder->id}", array_merge([
                'title' => 'Map feedback',
                'closes_at' => now()->addWeek()->format('Y-m-d\TH:i'),
            ], $body));
    }

    private function close(MapPoll $poll)
    {
        return $this->actingAs($this->admin)->post("/admin/map-polls/{$this->ladder->id}/{$poll->id}/close");
    }

    public function test_opening_copies_only_valid_maps_with_their_position_name_and_image(): void
    {
        $maps = $this->poolMaps();
        $maps[3]->forceFill(['valid' => false])->save();
        $maps[1]->forceFill(['description' => ''])->save();
        DB::table('maps')->where('id', $maps[0]->map_id)->update(['image_path' => 'images/maps/a.png']);

        $this->submit()->assertRedirect("/admin/map-polls/{$this->ladder->id}")->assertSessionHas('success');

        $poll = MapPoll::sole();
        $this->assertTrue($poll->isOpen());
        $this->assertSame('Map feedback', $poll->title);
        $this->assertSame($this->ladder->map_pool_id, $poll->map_pool_id);
        $this->assertTrue($poll->closes_at->equalTo(now()->addWeek()->startOfMinute()));

        $copies = $poll->maps()->get();
        $this->assertSame([$maps[0]->id, $maps[1]->id, $maps[2]->id], $copies->pluck('qm_map_id')->all());
        $this->assertSame([0, 1, 2], $copies->pluck('bit_idx')->all());
        $this->assertSame($maps[0]->description, $copies[0]->name);
        $this->assertSame($maps[1]->map->name, $copies[1]->name);
        $this->assertSame('images/maps/a.png', $copies[0]->image_path);
        $this->assertNull($copies[2]->image_path);
    }

    public function test_two_ladders_can_have_open_polls_with_their_own_maps(): void
    {
        $other = $this->makePollLadder('o', 'Other ladder');
        $otherAdmin = $this->makeAdmin('otherboss', $other);

        $this->submit()->assertSessionHas('success');
        $this->submit([], $other, $otherAdmin)->assertSessionHas('success');

        foreach ([$this->ladder, $other] as $ladder)
        {
            $this->assertSame(
                $this->poolMaps($ladder)->pluck('id')->all(),
                MapPoll::openFor($ladder)->maps()->pluck('qm_map_id')->all()
            );
        }
    }

    public function test_each_invalid_title_or_close_time_is_refused_and_named(): void
    {
        $cases = [
            [['title' => ''], 'title', 'Enter a title.'],
            [['title' => str_repeat('a', 101)], 'title', 'The title can be at most 100 characters.'],
            [['closes_at' => ''], 'closes_at', 'Enter a close time.'],
            [['closes_at' => 'next week'], 'closes_at', 'Enter the close time as a date and time.'],
            [['closes_at' => now()->format('Y-m-d\TH:i')], 'closes_at', 'The close time must be in the future.'],
        ];

        foreach ($cases as [$body, $field, $message])
        {
            $this->submit($body)->assertSessionHasErrors([$field => $message]);
            $this->assertSame(0, MapPoll::count());
        }

        $this->submit(['title' => str_repeat('a', 100)])->assertSessionHas('success');
    }

    private function assertRefused(string $message): void
    {
        $count = MapPoll::count();

        $this->submit()->assertSessionHas('error', $message)->assertSessionHasInput('title', 'Map feedback');
        $this->actingAs($this->admin)->get("/admin/map-polls/{$this->ladder->id}")->assertSee($message);
        $this->assertSame($count, MapPoll::count());
    }

    public function test_a_ladder_with_an_open_poll_refuses_another(): void
    {
        $this->openPoll();

        $this->assertRefused('This ladder already has an open poll.');
    }

    public function test_a_ladder_without_a_map_pool_is_refused(): void
    {
        DB::table('ladders')->where('id', $this->ladder->id)->update(['map_pool_id' => null]);

        $this->assertRefused('This ladder has no map pool.');
    }

    public function test_a_pool_without_valid_maps_is_refused(): void
    {
        QmMap::where('map_pool_id', $this->ladder->map_pool_id)->update(['valid' => false]);

        $this->assertRefused("This ladder's map pool has no valid maps.");
    }

    public function test_a_clan_ladder_is_refused(): void
    {
        DB::table('ladders')->where('id', $this->ladder->id)->update(['clans_allowed' => true]);

        $this->assertRefused('Clan ladders do not have map polls.');
    }

    public function test_a_closed_poll_does_not_block_a_new_one(): void
    {
        $this->openPoll(closesAt: now()->addHour());
        $this->travel(2)->hours();

        $this->submit()->assertSessionHas('success');
        $this->assertSame(2, MapPoll::count());
    }

    public function test_opening_locks_the_ladder_before_looking_for_an_open_poll(): void
    {
        DB::enableQueryLog();
        $this->openPoll();
        $queries = collect(DB::getQueryLog())->pluck('query')->values();
        DB::disableQueryLog();

        $lock = $queries->search(fn ($q) => str_contains($q, 'from `ladders`') && str_contains($q, 'for update'));
        $check = $queries->search(fn ($q) => str_contains($q, 'from `map_polls`'));

        $this->assertNotFalse($lock);
        $this->assertNotFalse($check);
        $this->assertLessThan($check, $lock);
    }

    public function test_closing_early_records_the_time_and_closing_again_changes_nothing(): void
    {
        $poll = $this->openPoll();
        $this->travel(1)->hours();

        $this->close($poll)->assertSessionHas('success');
        $closedAt = $poll->fresh()->closed_at;
        $this->assertTrue($closedAt->equalTo(now()));
        $this->assertFalse($poll->fresh()->isOpen());

        $this->travel(1)->hours();
        $this->close($poll)->assertSessionHas('info', 'This poll is already closed.');
        $this->assertTrue($poll->fresh()->closed_at->equalTo($closedAt));
    }

    public function test_later_pool_edits_leave_the_poll_maps_and_votes_unchanged(): void
    {
        $poll = $this->openPoll();
        $ids = $this->mapIds($poll);
        $this->storeBallot($poll, $this->makeUser('voter'), [$ids[0]], [$ids[1]]);

        $snapshot = fn () => [
            DB::table('map_poll_maps')->orderBy('id')->get()->toArray(),
            DB::table('map_poll_votes')->orderBy('id')->get()->toArray(),
        ];
        $before = $snapshot();

        $maps = $this->poolMaps();
        $maps[0]->forceFill(['description' => 'Renamed', 'bit_idx' => 9])->save();
        DB::table('maps')->where('id', $maps[0]->map_id)->update(['name' => 'Renamed', 'image_path' => 'new.png']);
        $maps[1]->forceFill(['valid' => false])->save();
        $added = $maps[2]->replicate();
        $added->bit_idx = 4;
        $added->save();
        $maps[3]->delete();
        DB::table('ladders')->where('id', $this->ladder->id)
            ->update(['map_pool_id' => MapPool::factory()->create(['ladder_id' => $this->ladder->id])->id]);

        $this->assertEquals($before, $snapshot());
    }

    public function test_opening_and_closing_are_logged_with_the_admin_as_causer(): void
    {
        $this->submit();
        $poll = MapPoll::sole();
        $this->close($poll);

        $entries = Activity::where('subject_type', MapPoll::class)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $entries->pluck('event')->all());
        $this->assertSame([$this->admin->id, $this->admin->id], $entries->pluck('causer_id')->all());
        $this->assertArrayHasKey('closed_at', $entries[1]->properties['attributes']);
    }
}
