<?php

namespace Tests\Feature\MapPolls;

use App\Models\Ladder;
use App\Models\MapPoll;
use App\Services\MapPolls\MapPollService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MapPollBannerTest extends TestCase
{
    use RefreshDatabase;
    use MapPollTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        // The rankings page looks up per-ladder images, which a test ladder does not have.
        $this->withoutVite();
        $this->setUpLadder();
        $this->freezeSecond();
        $this->historyFor($this->ladder);
    }

    private function rankings(?Ladder $ladder = null)
    {
        $ladder ??= $this->ladder;

        return $this->get('/ladder/' . now()->format('n-Y') . '/' . $ladder->abbreviation)->assertOk();
    }

    private function banner(): ?string
    {
        preg_match('/<a [^>]*data-map-poll-banner>.*?<\/a>/s', $this->rankings()->getContent(), $matches);

        return $matches[0] ?? null;
    }

    public function test_the_banner_shows_only_on_the_ladder_with_an_open_poll(): void
    {
        $other = $this->makePollLadder('o', 'Other ladder');
        $this->historyFor($other);
        $poll = $this->openPoll(title: 'Which maps?');

        $this->rankings()
            ->assertSee('data-map-poll-banner', false)
            ->assertSee('Which maps?')
            ->assertSee($poll->closes_at->format('j M Y, H:i') . ' UTC')
            ->assertSee(route('map-polls.show', $poll->id));
        $this->rankings($other)->assertDontSee('data-map-poll-banner', false);
    }

    public function test_the_banner_goes_away_after_an_early_close(): void
    {
        app(MapPollService::class)->close($this->openPoll());

        $this->assertNull($this->banner());
    }

    public function test_the_banner_goes_away_after_the_close_time(): void
    {
        $this->openPoll(closesAt: now()->addHour());
        $this->assertNotNull($this->banner());

        $this->travel(2)->hours();

        $this->assertNull($this->banner());
    }

    public function test_every_visitor_gets_the_same_banner_on_a_publicly_cached_page(): void
    {
        $poll = $this->openPoll();
        $voter = $this->makeVoter('alice');
        $this->storeBallot($poll, $voter, [$this->mapIds($poll)[0]]);
        $guest = $this->banner();

        foreach ([$voter, $this->makeMod('mod')] as $user)
        {
            $this->actingAs($user);
            $this->assertSame($guest, $this->banner());
        }

        $this->assertNotNull($guest);
        $this->assertStringContainsString('public', (string) $this->rankings()->headers->get('Cache-Control'));
    }

    public function test_the_rankings_page_and_admin_index_work_before_the_tables_exist(): void
    {
        $mod = $this->makeMod('mod');
        $this->withoutPollTables(function () use ($mod)
        {
            $this->rankings()->assertDontSee('data-map-poll-banner', false);
            $this->actingAs($mod)->get('/admin')->assertOk();
        });
    }

    public function test_another_database_error_is_not_hidden(): void
    {
        // The table exists, so a failing query is a real error.
        DB::listen(function ($query)
        {
            if (str_contains($query->sql, 'from `map_polls`'))
            {
                throw new QueryException('testing', $query->sql, [], new \Exception('connection lost'));
            }
        });

        $this->expectException(QueryException::class);
        MapPoll::openFor($this->ladder);
    }
}
