<?php

namespace Tests\Feature\MapPolls;

use App\Models\MapPoll;
use App\Models\User;
use App\Services\MapPolls\MapPollResults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollResultsTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    private User $mod;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->freezeSecond();
        $this->mod = $this->makeMod('mod');

        foreach ($this->poolMaps() as $position => $map)
        {
            $map->forceFill(['description' => ['Delta', 'Alpha', 'Charlie', 'Bravo'][$position]])->save();
        }
    }

    private function url(MapPoll $poll, string $query = ''): string
    {
        return "/admin/map-polls/{$this->ladder->id}/{$poll->id}{$query}";
    }

    private function page(MapPoll $poll, string $query = '')
    {
        return $this->actingAs($this->mod)->get($this->url($poll, $query))->assertOk();
    }

    /** @return array [name => [likes, dislikes, net]] */
    private function totals(MapPoll $poll): array
    {
        return app(MapPollResults::class)->rows($poll, 'net', 'desc')
            ->mapWithKeys(fn ($row) => [$row['name'] => [$row['likes'], $row['dislikes'], $row['net']]])
            ->all();
    }

    public function test_likes_dislikes_net_score_and_turnout_are_totalled_per_map(): void
    {
        $poll = $this->openPoll();
        [$a, $b] = $this->mapIds($poll);
        foreach (['u1' => [[$a], [], 'one'], 'u2' => [[$a], [$b], 'two'], 'u3' => [[$a], [], null], 'u4' => [[], [$a], null]] as $name => [$likes, $dislikes, $comment])
        {
            $this->storeBallot($poll, $this->makeUser($name), $likes, $dislikes, $comment);
        }

        $this->assertEquals([
            'Delta' => [3, 1, 2],
            'Bravo' => [0, 0, 0],
            'Charlie' => [0, 0, 0],
            'Alpha' => [0, 1, -1],
        ], $this->totals($poll));
        $this->page($poll)
            ->assertSee('Ballots cast: 4')
            ->assertSeeInOrder(['one', 'two']);
    }

    public function test_accounts_linked_after_both_voted_count_once_with_the_later_ballot(): void
    {
        $poll = $this->openPoll();
        [$a, $b] = $this->mapIds($poll);
        $first = $this->makeUser('u1');
        $second = $this->makeUser('u2');
        $this->storeBallot($poll, $first, [$a], [], 'earlier comment');
        $this->travel(1)->minutes();
        $this->storeBallot($poll, $second, [$b], [], 'later comment');
        $this->link($first, $second);

        $results = app(MapPollResults::class);
        $this->assertSame(1, $results->turnout($poll));
        $this->assertSame(['later comment'], $results->comments($poll)->all());
        $this->assertSame([0, 0, 0], $this->totals($poll)['Delta']);
        $this->assertSame([1, 0, 1], $this->totals($poll)['Alpha']);
    }

    public function test_comments_show_in_text_order_without_names_and_escaped(): void
    {
        $poll = $this->openPoll();
        $this->storeBallot($poll, $this->makeUser('u1'), [], [], 'zebra <script>alert(1)</script> 🦓');
        $this->travel(1)->minutes();
        $this->storeBallot($poll, $this->makeUser('u2'), [], [], 'apple');

        $this->assertSame(
            ['apple', 'zebra <script>alert(1)</script> 🦓'],
            app(MapPollResults::class)->comments($poll)->all()
        );
        $this->page($poll)
            ->assertSeeInOrder(['apple', 'zebra'])
            ->assertSee('zebra <script>alert(1)</script> 🦓')
            ->assertDontSee('<script>alert(1)', false);
    }

    public function test_the_poll_list_and_results_never_identify_a_voter(): void
    {
        $poll = $this->openPoll();
        // A distinctive id, so it cannot match other numbers in the markup by chance.
        $voter = User::forceCreate([
            'id' => 987654,
            'name' => 'zzvoteraccount',
            'alias' => 'zzvoteralias',
            'email' => 'zzvoter@example.test',
            'password' => 'unused',
            'email_verified' => 1,
        ]);
        $this->makePlayerForLadder('zzvoterplayer', $this->ladder, $voter);
        $this->addGames($voter, 5);
        $this->storeBallot($poll, $voter, [$this->mapIds($poll)[0]], [], 'nice maps');

        $pages = [
            $this->actingAs($this->mod)->get("/admin/map-polls/{$this->ladder->id}")->getContent(),
            $this->page($poll)->assertSee('nice maps')->getContent(),
        ];

        foreach ($pages as $html)
        {
            foreach (['987654', 'zzvoteraccount', 'zzvoteralias', 'zzvoter@example.test', 'zzvoterplayer'] as $identity)
            {
                $this->assertStringNotContainsString($identity, $html);
            }
        }
    }

    public function test_every_column_sorts_both_ways_with_ties_by_name(): void
    {
        $poll = $this->openPoll();
        [$delta, $alpha, $charlie, $bravo] = $this->mapIds($poll);
        // Delta: 2 likes. Alpha: 1 like, 1 dislike. Charlie: 2 dislikes. Bravo: nothing.
        $this->storeBallot($poll, $this->makeUser('u1'), [$delta, $alpha], [$charlie]);
        $this->storeBallot($poll, $this->makeUser('u2'), [$delta], [$alpha, $charlie]);

        // Saved figures give known games and veto counts without any matches.
        $figures = [$delta => [5, 1], $alpha => [1, 3], $charlie => [5, 0], $bravo => [0, 2]];
        foreach ($figures as $id => [$games, $vetoes])
        {
            DB::table('map_poll_maps')->where('id', $id)->update(['games_played' => $games, 'vetoes' => $vetoes]);
        }
        DB::table('map_polls')->where('id', $poll->id)
            ->update(['stats_from' => now()->subDay(), 'stats_entries' => 4, 'stats_saved_at' => now(), 'closed_at' => now()]);
        $poll = MapPoll::with('maps')->find($poll->id);

        $expected = [
            'net' => [['Delta', 'Alpha', 'Bravo', 'Charlie'], ['Charlie', 'Alpha', 'Bravo', 'Delta']],
            'likes' => [['Delta', 'Alpha', 'Bravo', 'Charlie'], ['Bravo', 'Charlie', 'Alpha', 'Delta']],
            'dislikes' => [['Charlie', 'Alpha', 'Bravo', 'Delta'], ['Bravo', 'Delta', 'Alpha', 'Charlie']],
            'games' => [['Charlie', 'Delta', 'Alpha', 'Bravo'], ['Bravo', 'Alpha', 'Charlie', 'Delta']],
            'veto' => [['Alpha', 'Bravo', 'Delta', 'Charlie'], ['Charlie', 'Delta', 'Bravo', 'Alpha']],
        ];

        foreach ($expected as $sort => [$descending, $ascending])
        {
            foreach (['desc' => $descending, 'asc' => $ascending] as $direction => $names)
            {
                $rows = app(MapPollResults::class)->rows($poll, $sort, $direction);
                $this->assertSame($names, $rows->pluck('name')->all(), "$sort $direction");
                $this->page($poll, "?sort={$sort}&dir={$direction}")->assertSeeInOrder($names);
            }
        }

        $this->page($poll)->assertSeeInOrder($expected['net'][0]);
        $this->page($poll, '?sort=nonsense')->assertSeeInOrder($expected['net'][0]);
        $this->page($poll, '?sort[]=likes&dir[]=asc')->assertSeeInOrder($expected['net'][0]);
    }

    public function test_maps_without_a_veto_rate_come_last_both_ways_ordered_by_name(): void
    {
        $poll = $this->openPoll();

        foreach (['asc', 'desc'] as $direction)
        {
            $rows = app(MapPollResults::class)->rows($poll, 'veto', $direction);
            $this->assertSame([null, null, null, null], $rows->pluck('veto')->all());
            $this->assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta'], $rows->pluck('name')->all());
        }
    }

    public function test_results_follow_the_admin_access_rules_and_are_not_cached(): void
    {
        $poll = $this->openPoll();
        $other = $this->makePollLadder('o', 'Other ladder');
        $otherPoll = $this->openPoll($other);

        $this->get($this->url($poll))->assertRedirect('/auth/login');
        $this->actingAs($this->makeUser('nobody'))->get($this->url($poll))->assertStatus(401);
        $this->actingAs($this->makeMod('othermod', $other))->get($this->url($poll))->assertStatus(401);
        $this->actingAs($this->mod)->get($this->url($otherPoll))->assertNotFound();
        $this->actingAs($this->makeAdmin('boss'))->get($this->url($poll))->assertOk();

        $header = (string) $this->page($poll)->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $header);
        $this->assertStringContainsString('private', $header);
        $this->assertStringNotContainsString('public', $header);
    }
}
