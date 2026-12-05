<?php

namespace Tests\Unit\LadderEvents;

use App\Services\LadderEvents\LadderEventDefinition;
use App\Services\LadderEvents\ProjectedWinnings;
use Tests\TestCase;

class ProjectedWinningsTest extends TestCase
{
    const SLUG = 'ra2-2v2-holiday-2026';

    private LadderEventDefinition $def;

    protected function setUp(): void
    {
        parent::setUp();
        $this->def = LadderEventDefinition::fromConfig(self::SLUG, config('ladder_events.' . self::SLUG));
    }

    private function e(int $key, string $name, int $place, bool $tied = false): array
    {
        return ['user_key' => $key, 'name' => $name, 'url' => "/player/$name", 'place' => $place, 'tied' => $tied, 'value' => 1];
    }

    private function card(string $key, array $prizes, array $entries, array $extra = []): array
    {
        return array_merge([
            'key' => $key, 'title' => ucfirst($key), 'type' => 'count', 'status' => 'live',
            'prizes' => $prizes, 'result' => null, 'entries' => $entries,
        ], $extra);
    }

    private function rowFor(array $out, string $name): array
    {
        foreach ($out['rows'] as $row)
        {
            if ($row['name'] === $name)
            {
                return $row;
            }
        }
        $this->fail("no row for $name");
    }

    public function test_adds_standings_and_awards_per_player_and_sorts_by_total(): void
    {
        $out = ProjectedWinnings::fromPayload([
            'standings' => [$this->e(1, 'Ann', 1) + ['prize' => 300], $this->e(2, 'Bob', 2) + ['prize' => 150]],
            'awards' => [
                $this->card('most_games', [50, 40, 30, 20], [$this->e(2, 'Bob', 1), $this->e(1, 'Ann', 2), $this->e(3, 'Cid', 3)]),
                $this->card('most_wins', [60], [$this->e(2, 'Bob', 1), $this->e(1, 'Ann', 2)]),
            ],
        ], $this->def);

        $this->assertSame(['Ann', 'Bob', 'Cid'], array_column($out['rows'], 'name'));
        $this->assertSame(340, $this->rowFor($out, 'Ann')['total']);     // 300 + 40
        $this->assertSame(260, $this->rowFor($out, 'Bob')['total']);     // 150 + 60 + 50
        $this->assertSame(30, $this->rowFor($out, 'Cid')['total']);
        $this->assertSame([150, 60, 50], array_column($this->rowFor($out, 'Bob')['awards'], 'amount'), 'standings prize listed with the awards, biggest first');
        $this->assertSame(['Overall standings', 'Most_wins', 'Most_games'], array_column($this->rowFor($out, 'Bob')['awards'], 'title'));
        $this->assertSame([1, 2], array_column($this->rowFor($out, 'Ann')['awards'], 'place'), 'place shown on multi-prize awards and standings');
        $this->assertNull($this->rowFor($out, 'Bob')['awards'][1]['place'], 'no place on single-prize awards');
        $this->assertSame('/player/Ann', $this->rowFor($out, 'Ann')['url']);
    }

    public function test_tied_players_share_the_prizes_of_the_places_they_span(): void
    {
        $out = ProjectedWinnings::fromPayload([
            'standings' => [],
            'awards' => [
                $this->card('most_games', [50, 40, 30, 20], [$this->e(1, 'Ann', 1, true), $this->e(2, 'Bob', 1, true), $this->e(3, 'Cid', 3)]),
                $this->card('most_wins', [60], [$this->e(1, 'Ann', 1, true), $this->e(2, 'Bob', 1, true), $this->e(3, 'Cid', 1, true)]),
                $this->card('chase_the_stars', [25], [$this->e(1, 'Ann', 1, true), $this->e(3, 'Cid', 1, true)]),
            ],
        ], $this->def);

        $ann = $this->rowFor($out, 'Ann');
        $this->assertSame(45 + 20 + 12.5, $ann['total']);
        $this->assertTrue($ann['awards'][0]['tied']);
        $this->assertSame(30 + 20 + 12.5, $this->rowFor($out, 'Cid')['total']);
        $this->assertEquals(50 + 40 + 30 + 60 + 25, $out['projected'], 'ties never pay out more than the prizes');
    }

    public function test_upcoming_and_undecided_manual_awards_pay_nobody(): void
    {
        $out = ProjectedWinnings::fromPayload([
            'standings' => [],
            'awards' => [
                $this->card('santa_cubaus', [25], [$this->e(1, 'Ann', 1)], ['status' => 'upcoming']),
                $this->card('giant_killer', [50], [], ['type' => 'manual']),
            ],
        ], $this->def);

        $this->assertSame([], $out['rows']);
        $this->assertSame(0, $out['projected']);
    }

    public function test_organiser_result_takes_first_prize(): void
    {
        $result = ['kind' => 'override', 'user_key' => 9, 'name' => 'Zed'];
        $out = ProjectedWinnings::fromPayload([
            'standings' => [],
            'awards' => [
                $this->card('giant_killer', [50], [], ['type' => 'manual', 'result' => $result]),
                $this->card('most_games', [50, 40, 30, 20], [$this->e(1, 'Ann', 1), $this->e(2, 'Bob', 2), $this->e(9, 'Zed', 3)], ['result' => $result]),
            ],
        ], $this->def);

        $this->assertSame(100 + 30, $this->rowFor($out, 'Zed')['total'], 'manual + override 1st + own computed 3rd');
        $this->assertSame('/player/Zed', $this->rowFor($out, 'Zed')['url'], 'url looked up from the entries');
        $this->assertNotContains('Ann', array_column($out['rows'], 'name'), 'computed 1st is overridden');
        $this->assertSame(40, $this->rowFor($out, 'Bob')['total']);
    }

    public function test_totals_against_the_prize_pool(): void
    {
        $out = ProjectedWinnings::fromPayload([
            'standings' => [$this->e(1, 'Ann', 1) + ['prize' => 300]],
            'awards' => [$this->card('most_wins', [60], [$this->e(2, 'Bob', 1)])],
        ], $this->def);

        $this->assertSame(1900, $out['pool']);
        $this->assertSame(360, $out['projected']);
        $this->assertSame(1540, $out['open']);
        $this->assertSame(2, $out['players']);

        $places = 0;
        foreach ($this->def->awards as $a)
        {
            $places += count($a->prizes);
        }
        $this->assertSame($places - 2, $out['open_prizes']);
    }
}
