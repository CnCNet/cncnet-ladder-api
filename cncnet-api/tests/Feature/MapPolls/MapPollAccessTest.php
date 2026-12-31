<?php

namespace Tests\Feature\MapPolls;

use App\Models\MapPoll;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollAccessTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLadder();
        $this->freezeSecond();
    }

    private function url(string $suffix = ''): string
    {
        return "/admin/map-polls/{$this->ladder->id}{$suffix}";
    }

    private function newPollBody(): array
    {
        return ['title' => 'Another', 'closes_at' => now()->addWeek()->format('Y-m-d\TH:i')];
    }

    private function assertNoStore($response): void
    {
        $header = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $header);
        $this->assertStringContainsString('private', $header);
        $this->assertStringNotContainsString('public', $header);
    }

    public function test_a_guest_is_sent_to_sign_in_from_every_admin_route(): void
    {
        $poll = $this->openPoll();

        foreach (['/admin/map-polls', $this->url()] as $url)
        {
            $this->get($url)->assertRedirect('/auth/login');
        }
        $this->post($this->url(), $this->newPollBody())->assertRedirect('/auth/login');
        $this->post($this->url("/{$poll->id}/close"))->assertRedirect('/auth/login');

        $this->assertTrue($poll->fresh()->isOpen());
        $this->assertSame(1, MapPoll::count());
    }

    public function test_an_admin_sees_the_controls_and_responses_are_not_cached(): void
    {
        $admin = $this->makeAdmin('boss');
        $poll = $this->openPoll();

        $index = $this->actingAs($admin)->get('/admin/map-polls');
        $index->assertRedirect($this->url());
        $this->assertNoStore($index);

        $page = $this->actingAs($admin)->get($this->url());
        $page->assertOk()->assertSee('Open a poll')->assertSee($this->url("/{$poll->id}/close"));
        $this->assertNoStore($page);

        $close = $this->actingAs($admin)->post($this->url("/{$poll->id}/close"));
        $close->assertRedirect($this->url());
        $this->assertNoStore($close);

        $store = $this->actingAs($admin)->post($this->url(), $this->newPollBody());
        $store->assertRedirect($this->url());
        $this->assertNoStore($store);
        $this->assertSame(2, MapPoll::count());
    }

    public function test_a_moderator_sees_polls_but_cannot_open_or_close_them(): void
    {
        $mod = $this->makeMod('mod');
        $poll = $this->openPoll();

        $this->actingAs($mod)->get($this->url())
            ->assertOk()
            ->assertSee('Map feedback')
            ->assertDontSee('Open a poll')
            ->assertDontSee($this->url("/{$poll->id}/close"));

        $this->actingAs($mod)->post($this->url("/{$poll->id}/close"))->assertStatus(401);
        $this->actingAs($mod)->post($this->url(), $this->newPollBody())->assertStatus(401);
        $this->assertTrue($poll->fresh()->isOpen());
        $this->assertSame(1, MapPoll::count());
    }

    public function test_normal_users_and_other_ladders_moderators_are_refused(): void
    {
        $other = $this->makePollLadder('o', 'Other ladder');
        $poll = $this->openPoll();

        foreach ([$this->makeUser('nobody'), $this->makeMod('othermod', $other)] as $user)
        {
            $page = $this->actingAs($user)->get($this->url());
            $page->assertStatus(401);
            $this->assertNoStore($page);
            $this->actingAs($user)->post($this->url(), $this->newPollBody())->assertStatus(401);
            $this->actingAs($user)->post($this->url("/{$poll->id}/close"))->assertStatus(401);
        }

        $this->actingAs($this->makeUser('plain'))->get('/admin/map-polls')->assertStatus(401);
        $this->assertTrue($poll->fresh()->isOpen());
        $this->assertSame(1, MapPoll::count());
    }

    public function test_a_poll_under_another_ladders_url_is_not_found(): void
    {
        $other = $this->makePollLadder('o', 'Other ladder');
        $admin = $this->makeAdmin('boss');
        $poll = $this->openPoll($other);

        $this->actingAs($admin)->post($this->url("/{$poll->id}/close"))->assertNotFound();
        $this->assertTrue($poll->fresh()->isOpen());
    }

    public function test_the_ladder_selector_lists_only_moderated_non_clan_ladders(): void
    {
        $clan = $this->makePollLadder('c', 'Aaa clan ladder');
        DB::table('ladders')->where('id', $clan->id)->update(['clans_allowed' => true]);
        $unrelated = $this->makePollLadder('u', 'Unrelated ladder');
        $second = $this->makePollLadder('s', 'Zzz second ladder');

        $mod = $this->makeMod('mod');
        $this->makeStaffFor($mod, [$clan, $second]);

        $this->actingAs($mod)->get('/admin/map-polls')->assertRedirect($this->url());
        $this->actingAs($mod)->get($this->url())
            ->assertSee('Zzz second ladder')
            ->assertDontSee('Aaa clan ladder')
            ->assertDontSee('Unrelated ladder');
    }

    private function makeStaffFor($user, array $ladders): void
    {
        foreach ($ladders as $ladder)
        {
            $row = \App\Models\LadderAdmin::findOrCreate($user->id, $ladder->id);
            $row->admin = false;
            $row->moderator = true;
            $row->tester = false;
            $row->save();
        }
    }

    public function test_a_moderator_of_only_clan_ladders_gets_not_found(): void
    {
        $mod = $this->makeMod('mod');
        DB::table('ladders')->where('id', $this->ladder->id)->update(['clans_allowed' => true]);

        $this->actingAs($mod)->get('/admin/map-polls')->assertNotFound();
    }

    public function test_the_admin_index_links_to_map_polls(): void
    {
        $this->historyFor($this->ladder);

        $this->actingAs($this->makeMod('mod'))->get('/admin')
            ->assertOk()
            ->assertSee(route('admin.map-polls'));
    }

    public function test_the_list_shows_open_and_closed_polls_newest_first(): void
    {
        $this->openPoll(title: 'First poll', closesAt: now()->addHour());
        $this->travel(2)->hours();
        $second = $this->openPoll(title: 'Second poll', closesAt: now()->addHour());
        app(\App\Services\MapPolls\MapPollService::class)->close($second);
        $third = $this->openPoll(title: 'Third poll');

        $this->actingAs($this->makeMod('mod'))->get($this->url())
            ->assertOk()
            ->assertSeeInOrder([
                'Third poll', 'Open', $third->closes_at->format('j M Y, H:i'), $this->url("/{$third->id}"),
                'Second poll', 'Closed', $this->url("/{$second->id}"),
                'First poll', 'Closed',
            ]);
    }
}
