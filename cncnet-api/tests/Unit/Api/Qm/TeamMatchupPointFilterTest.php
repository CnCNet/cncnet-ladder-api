<?php

namespace Tests\Unit\Api\Qm;

use App\Extensions\Qm\Matchup\TeamMatchupHandler;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\QmLadderRules;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Models\UserSettings;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 2v2 point filter behaviour in TeamMatchupHandler, using in-memory entries (no database).
 */
class TeamMatchupPointFilterTest extends TestCase
{
    private function handler(): TeamMatchupHandler
    {
        return (new ReflectionClass(TeamMatchupHandler::class))->newInstanceWithoutConstructor();
    }

    private function rules(): QmLadderRules
    {
        $rules = new QmLadderRules();
        $rules->max_points_difference = 400;
        $rules->points_per_second = 0.5;
        return $rules;
    }

    /**
     * @param bool|null $filterOff true = point filter disabled, false = enabled, null = no user_settings row
     */
    private function entry(
        int $id,
        int $points,
        ?bool $filterOff,
        int $waitSeconds = 0,
        bool $observer = false,
        ?string $observerMode = null
    ): QmQueueEntry {
        $settings = null;
        if ($filterOff !== null)
        {
            $settings = new UserSettings();
            $settings->disabledPointFilter = $filterOff;
            $settings->observer_mode = $observerMode ?? UserSettings::OBSERVER_MODE_PLAY;
        }

        $user = new User();
        $user->setRelation('userSettings', $settings);

        $player = new Player();
        $player->username = "Player{$id}";
        $player->setRelation('user', $user);

        $qmPlayer = new QmMatchPlayer();
        $qmPlayer->is_observer = $observer;
        $qmPlayer->setRelation('player', $player);

        $ladder = new Ladder();
        $ladder->setRelation('qmLadderRules', $this->rules());
        $history = new LadderHistory();
        $history->setRelation('ladder', $ladder);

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
        $method->setAccessible(true);
        $result = $method->invoke($this->handler(), $current, collect($opponents), $this->rules());

        return $result->pluck('id')->all();
    }

    private function groupValid(array $players): bool
    {
        $method = new ReflectionMethod(TeamMatchupHandler::class, 'allPlayersInRange');
        $method->setAccessible(true);

        return $method->invoke($this->handler(), collect($players), $this->rules());
    }

    private function search(QmQueueEntry $current, array $opponents): Collection
    {
        return $this->handler()->getEntriesInPointRange2v2($current, collect($opponents));
    }

    /** A 1000 (off), B 1350 (on), C 1700 (off), D 1600 (off) */
    private function mixedGroup(bool $dFilterOff = true, bool $dHasSettings = true): array
    {
        return [
            $this->entry(1, 1000, true),
            $this->entry(2, 1350, false),
            $this->entry(3, 1700, true),
            $this->entry(4, 1600, $dHasSettings ? $dFilterOff : null),
        ];
    }

    // ---- initial filter ----

    public function test_both_disabled_pass_initial_filter_with_gap_over_1000(): void
    {
        $this->assertSame([2], $this->filter($this->entry(1, 1500, true), [$this->entry(2, 100, true)]));
    }

    public function test_both_disabled_pass_initial_filter_at_or_below_400_points(): void
    {
        $this->assertSame([2], $this->filter($this->entry(1, 300, true), [$this->entry(2, 1200, true)]));
    }

    public function test_both_disabled_still_pass_with_gap_under_1000(): void
    {
        $this->assertSame([2], $this->filter($this->entry(1, 1000, true), [$this->entry(2, 1900, true)]));
    }

    public function test_only_current_disabled_uses_normal_range(): void
    {
        $this->assertSame([], $this->filter($this->entry(1, 1000, true), [$this->entry(2, 1500, false)]));
    }

    public function test_only_opponent_disabled_uses_normal_range(): void
    {
        $this->assertSame([], $this->filter($this->entry(1, 1000, false), [$this->entry(2, 1500, true)]));
    }

    public function test_both_enabled_in_range_passes(): void
    {
        $this->assertSame([2], $this->filter($this->entry(1, 1000, false), [$this->entry(2, 1350, false)]));
    }

    public function test_wait_time_bonus_still_extends_range(): void
    {
        $this->assertSame([2], $this->filter($this->entry(1, 1000, false, 300), [$this->entry(2, 1500, false)]));
    }

    public function test_user_without_settings_counts_as_filter_on_in_initial_filter(): void
    {
        $this->assertSame([], $this->filter($this->entry(1, 1000, true), [$this->entry(2, 2000, null)]));
    }

    public function test_observer_excluded_even_when_both_disabled(): void
    {
        $this->assertSame([], $this->filter($this->entry(1, 1000, true), [$this->entry(2, 1000, true, 0, true)]));
    }

    public function test_play_and_observe_opponent_passes_when_both_disabled(): void
    {
        $opponent = $this->entry(2, 3000, true, 0, false, UserSettings::OBSERVER_MODE_PLAY_AND_OBSERVE);
        $this->assertSame([2], $this->filter($this->entry(1, 1000, true), [$opponent]));
    }

    public function test_initial_filter_logs_when_passed_because_both_disabled(): void
    {
        Log::spy();
        $this->filter($this->entry(1, 1500, true), [$this->entry(2, 100, true)]);

        Log::shouldHaveReceived('debug')->withArgs(
            fn ($m) => str_contains($m, 'Player2') && str_contains($m, 'both disabled point filter')
        )->once();
    }

    // ---- group validation ----

    public function test_group_all_disabled_accepted_with_large_gaps(): void
    {
        $this->assertTrue($this->groupValid([
            $this->entry(1, 100, true),
            $this->entry(2, 1200, true),
            $this->entry(3, 2400, true),
            $this->entry(4, 3600, true),
        ]));
    }

    public function test_mixed_group_accepted_when_out_of_range_pairs_both_disabled(): void
    {
        $this->assertTrue($this->groupValid($this->mixedGroup()));
    }

    public function test_mixed_group_rejected_when_one_out_of_range_pair_has_filter_on(): void
    {
        $this->assertFalse($this->groupValid($this->mixedGroup(false)));
    }

    public function test_user_without_settings_counts_as_filter_on_in_group_check(): void
    {
        $this->assertFalse($this->groupValid($this->mixedGroup(true, false)));
    }

    public function test_group_all_enabled_in_range_accepted(): void
    {
        $this->assertTrue($this->groupValid([
            $this->entry(1, 1000, false),
            $this->entry(2, 1100, false),
            $this->entry(3, 1200, false),
            $this->entry(4, 1300, false),
        ]));
    }

    public function test_group_table_marks_pairs_passed_because_both_disabled(): void
    {
        Log::spy();
        $this->groupValid($this->mixedGroup());

        $lines = [];
        Log::shouldHaveReceived('debug')->withArgs(function ($m) use (&$lines) {
            $lines[] = $m;
            return true;
        });

        $find = fn (string $a, string $b) => collect($lines)->first(
            fn ($l) => str_contains($l, $a) && str_contains($l, $b) && str_contains($l, '<->')
        );

        $this->assertStringContainsString('both disabled point filter', $find('Player1', 'Player3'));
        $this->assertStringContainsString('both disabled point filter', $find('Player1', 'Player4'));
        $this->assertStringNotContainsString('both disabled point filter', $find('Player1', 'Player2'));
    }

    // ---- full point range search ----

    public function test_filter_on_player_gets_no_match_when_others_disabled_and_far(): void
    {
        $x = $this->entry(1, 1000, false);
        $others = [$this->entry(2, 2500, true), $this->entry(3, 2600, true), $this->entry(4, 2700, true)];

        $this->assertCount(0, $this->search($x, $others));
    }

    public function test_disabled_players_do_not_pull_in_far_filter_on_player(): void
    {
        $x = $this->entry(1, 1000, false);
        $a = $this->entry(2, 2500, true);

        $this->assertCount(0, $this->search($a, [$this->entry(3, 2600, true), $this->entry(4, 2700, true), $x]));
    }

    public function test_point_range_search_returns_mixed_group(): void
    {
        [$a, $b, $c, $d] = $this->mixedGroup();

        $result = $this->search($a, [$b, $c, $d]);

        $this->assertEqualsCanonicalizing([1, 2, 3, 4], $result->pluck('id')->all());
    }

    public function test_point_range_search_runs_no_queries(): void
    {
        [$a, $b, $c, $d] = $this->mixedGroup();

        DB::enableQueryLog();
        $this->search($a, [$b, $c, $d]);

        $this->assertSame([], DB::getQueryLog());
    }
}
