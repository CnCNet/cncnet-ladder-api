<?php

namespace Tests\Feature\MapPolls;

use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Models\User;
use App\Services\MapPolls\MapPollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class MapPollVotingTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    private const STATEMENT = 'Moderators see totals and comments, not who cast them.';

    private User $voter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->freezeSecond();
        $this->voter = $this->makeVoter('alice');
    }

    /** A poll on 22 maps, enough to go over both limits. */
    private function openBigPoll(): MapPoll
    {
        $source = $this->poolMaps()->first();
        for ($position = 4; $position < 22; $position++)
        {
            $copy = $source->replicate();
            $copy->bit_idx = $position;
            $copy->description = "Extra map {$position}";
            $copy->save();
        }

        return $this->openPoll();
    }

    private function vote(MapPoll $poll, array $body)
    {
        return $this->actingAs($this->voter)->post("/map-polls/{$poll->id}", $body);
    }

    private function page(MapPoll $poll)
    {
        return $this->actingAs($this->voter)->get("/map-polls/{$poll->id}");
    }

    /** @return array [liked ids, disliked ids, comment] */
    private function stored(): array
    {
        $ballot = MapPollBallot::sole();
        $ids = fn (bool $isLike) => $ballot->votes()->where('is_like', $isLike)->orderBy('map_poll_map_id')
            ->pluck('map_poll_map_id')->all();

        return [$ids(true), $ids(false), $ballot->comment];
    }

    private function checkbox(string $list, int $id): string
    {
        return '/name="' . $list . '\[\]" value="' . $id . '"[^>]*?\schecked[\s>]/';
    }

    public function test_a_guest_sees_the_title_for_link_previews_but_no_ballot(): void
    {
        $poll = $this->openPoll(title: 'January map poll');

        $this->get("/map-polls/{$poll->id}")
            ->assertOk()
            ->assertSee('<meta property="og:title" content="January map poll - CnCNet" />', false)
            ->assertSee('Log in to vote')
            ->assertDontSee('data-map-poll', false);
        $this->post("/map-polls/{$poll->id}", ['likes' => [$this->mapIds($poll)[0]]])->assertRedirect('/auth/login');
    }

    public function test_a_guest_is_not_told_about_private_or_unknown_polls(): void
    {
        $poll = $this->openPoll(title: 'Secret poll');
        \Illuminate\Support\Facades\DB::table('ladders')->where('id', $this->ladder->id)->update(['private' => true]);

        $this->get("/map-polls/{$poll->id}")->assertRedirect('/auth/login');
        $this->get('/map-polls/999999')->assertRedirect('/auth/login');
    }

    public function test_a_guest_is_sent_to_sign_in_and_returned_to_the_poll(): void
    {
        $poll = $this->openPoll();
        DB::table('users')->where('id', $this->voter->id)->update(['email' => 'alice@test.com']);

        $this->get("/map-polls/{$poll->id}")->assertOk();
        $this->post('/auth/login', ['email' => 'alice@test.com', 'password' => 'alice'])
            ->assertRedirect("/map-polls/{$poll->id}");
    }

    public function test_the_page_shows_all_maps_the_saved_ballot_and_what_is_left(): void
    {
        DB::table('maps')->where('id', $this->poolMaps()->first()->map_id)->update(['image_path' => 'images/maps/a.png']);
        $poll = $this->openPoll();
        [$a, $b, $c, $d] = $this->mapIds($poll);
        $this->storeBallot($poll, $this->voter, [$a, $b], [$c], 'More water maps please');

        $response = $this->page($poll);

        $response->assertOk()
            ->assertSee($poll->maps->pluck('name')->all())
            ->assertSee('images/maps/a.png')
            ->assertSee('No image')
            ->assertSee('More water maps please')
            ->assertSee($poll->closes_at->format('j M Y, H:i') . ' UTC')
            ->assertSee(self::STATEMENT)
            ->assertSeeInOrder(['data-limit="10">8</strong>', 'data-limit="10">9</strong>'], false);
        $html = $response->getContent();
        $this->assertMatchesRegularExpression($this->checkbox('likes', $a), $html);
        $this->assertMatchesRegularExpression($this->checkbox('likes', $b), $html);
        $this->assertMatchesRegularExpression($this->checkbox('dislikes', $c), $html);
        $this->assertSame(3, preg_match_all('/\schecked[\s>]/', $html));
        $this->assertStringContainsString('aria-label="Like ' . e($poll->maps[3]->name) . '"', $html);
    }

    public function test_a_full_ballot_with_a_multi_line_comment_is_saved(): void
    {
        $poll = $this->openBigPoll();
        $ids = $this->mapIds($poll);
        // 500 characters once each line break counts as one.
        $comment = str_repeat("a\r\n", 249) . 'bc';

        $this->vote($poll, ['likes' => array_slice($ids, 0, 10), 'dislikes' => array_slice($ids, 10, 10), 'comment' => $comment])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/map-polls/{$poll->id}");

        $this->assertSame(
            [array_slice($ids, 0, 10), array_slice($ids, 10, 10), str_replace("\r\n", "\n", $comment)],
            $this->stored()
        );
        $this->page($poll)->assertSee('Your votes are saved.')->assertSee('Save changes');
    }

    public function test_a_blank_comment_is_stored_as_none(): void
    {
        $poll = $this->openPoll();
        $id = $this->mapIds($poll)[0];

        $this->vote($poll, ['dislikes' => [$id], 'comment' => '   '])->assertSessionHas('success');

        $this->assertSame([[], [$id], null], $this->stored());
        $this->assertNull(DB::table('map_poll_ballots')->value('comment'));
    }

    public function test_saving_again_replaces_the_votes_and_the_comment(): void
    {
        $poll = $this->openPoll();
        [$a, $b, $c] = $this->mapIds($poll);
        $this->vote($poll, ['likes' => [$a, $b], 'comment' => 'first']);

        $this->vote($poll, ['likes' => [$c]])->assertSessionHas('success');

        $this->assertSame([[$c], [], null], $this->stored());
        $this->assertSame(1, DB::table('map_poll_votes')->count());
    }

    public function test_each_invalid_ballot_is_named_keeps_the_input_and_changes_nothing(): void
    {
        $poll = $this->openBigPoll();
        $ids = $this->mapIds($poll);
        $otherPoll = $this->openPoll($this->makePollLadder('o', 'Other ladder'));
        $foreign = $this->mapIds($otherPoll)[0];
        $this->storeBallot($poll, $this->voter, [$ids[0]], [$ids[1]], 'saved');

        $cases = [
            [['likes' => array_slice($ids, 0, 11)], 'You can like up to 10 maps.'],
            [['dislikes' => array_slice($ids, 0, 11)], 'You can dislike up to 10 maps.'],
            [['likes' => [$ids[2]], 'dislikes' => [$ids[2]]], 'A map cannot be both liked and disliked.'],
            [['likes' => [$ids[2], $ids[2]]], 'The same map was selected twice.'],
            [[], 'Choose at least one map to like or dislike.'],
            [['comment' => 'only words'], 'Choose at least one map to like or dislike.'],
            [['likes' => [$foreign]], 'One of the selected maps is not in this poll.'],
            [['likes' => [$ids[2]], 'comment' => str_repeat('a', 501)], 'The comment can be at most 500 characters.'],
        ];

        foreach ($cases as [$body, $message])
        {
            $this->vote($poll, $body)->assertRedirect("/map-polls/{$poll->id}")->assertSessionHasInput($body);
            $this->assertContains($message, session('errors')->all(), $message);

            $page = $this->page($poll)->assertSee($message);
            if (isset($body['comment']))
            {
                $page->assertSee($body['comment']);
            }
            if (isset($body['likes']) && $body['likes'][0] !== $foreign)
            {
                $this->assertMatchesRegularExpression($this->checkbox('likes', $body['likes'][0]), $page->getContent());
            }

            $this->assertSame([[$ids[0]], [$ids[1]], 'saved'], $this->stored());
        }
    }

    public function test_nothing_is_saved_once_the_close_time_has_passed(): void
    {
        $poll = $this->openPoll(closesAt: now()->addHour());
        $this->page($poll)->assertSee('data-map-poll', false);
        $this->travel(2)->hours();

        $this->vote($poll, ['likes' => [$this->mapIds($poll)[0]]])->assertSessionHas('error', 'This poll has closed.');

        $this->assertSame(0, MapPollBallot::count());
        $this->page($poll)->assertSee('This poll has closed.')->assertDontSee('data-map-poll', false);
    }

    public function test_nothing_is_saved_after_an_early_close(): void
    {
        $poll = $this->openPoll();
        app(MapPollService::class)->close($poll);

        $this->vote($poll, ['likes' => [$this->mapIds($poll)[0]]])->assertSessionHas('error', 'This poll has closed.');

        $this->assertSame(0, MapPollBallot::count());
        $this->page($poll)
            ->assertSee('This poll has closed.')
            ->assertSee(now()->format('j M Y, H:i') . ' UTC')
            ->assertDontSee('<form method="POST" action="' . route('map-polls.ballot', $poll->id), false);
    }

    public function test_an_unknown_poll_is_not_found(): void
    {
        $this->actingAs($this->voter)->get('/map-polls/999')->assertNotFound();
        $this->actingAs($this->voter)->post('/map-polls/999', ['likes' => [1]])->assertNotFound();
    }

    public function test_the_title_map_names_and_comment_are_escaped(): void
    {
        $text = '<script>alert(1)</script> 🔥';
        $this->poolMaps()->first()->forceFill(['description' => $text])->save();
        $poll = $this->openPoll(title: $text);
        $this->storeBallot($poll, $this->voter, [$this->mapIds($poll)[0]], [], $text);

        $this->page($poll)
            ->assertDontSee('<script>alert(1)', false)
            ->assertSee($text);
    }

    public function test_voting_responses_are_not_cached(): void
    {
        $poll = $this->openPoll();

        foreach ([$this->page($poll), $this->vote($poll, ['likes' => [$this->mapIds($poll)[0]]]), $this->vote($poll, [])] as $response)
        {
            $header = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $header);
            $this->assertStringContainsString('private', $header);
            $this->assertStringNotContainsString('public', $header);
        }
    }

    public function test_saving_a_ballot_adds_nothing_to_the_activity_log(): void
    {
        $poll = $this->openPoll();
        [$a, $b] = $this->mapIds($poll);
        $count = Activity::count();

        $this->vote($poll, ['likes' => [$a], 'comment' => 'one']);
        $this->vote($poll, ['likes' => [$b], 'comment' => 'two']);

        $this->assertSame($count, Activity::count());
    }
}
