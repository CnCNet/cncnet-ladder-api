<?php

namespace Tests\Feature\UpsetAlerts;

use App\Models\Game;
use App\Models\UpsetAlert;
use App\Services\UpsetAlerts\UpsetDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpsetDetectorTest extends TestCase
{
    use RefreshDatabase;
    use UpsetAlertTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->setUpUpsetLadder();
    }

    /** @return array<int, int> */
    private function found(): array
    {
        return app(UpsetDetector::class)->newUpsets()->all();
    }

    public function test_winners_with_ninety_points_each_are_an_upset(): void
    {
        $game = $this->makeUpsetGame(['points' => [90, 90, -80, -80]]);

        $this->assertSame([$game->id], $this->found());
    }

    public function test_one_winner_below_ninety_points_is_not_an_upset(): void
    {
        $this->makeUpsetGame(['points' => [90, 89, -80, -80]]);

        $this->assertSame([], $this->found());
    }

    public function test_other_team_ladders_are_ignored(): void
    {
        $ladder = $this->makeUpsetLadder('yr-2v2');
        $this->makeUpsetGame(['ladder' => $ladder, 'history' => $this->makeLadderHistory($ladder), 'points' => [95, 95, -80, -80]]);

        $this->assertSame([], $this->found());
    }

    public function test_points_on_a_report_that_does_not_count_are_ignored(): void
    {
        $game = $this->makeUpsetGame(['points' => [60, 60, -50, -50]]);
        $this->addReport($game, ['points' => [92, 92, -78, -78], 'best' => false, 'age' => 200]);

        $this->assertSame([], $this->found());
    }

    public static function unclearResults(): array
    {
        return [
            'washed by an admin, without player rows' => [['names' => []]],
            'draw' => [['draw' => true]],
            'no winner' => [['won' => [false, false, false, false]]],
            'winners on both teams' => [['won' => [true, false, true, false]]],
            'a single team' => [['teams' => [0, 0, 0, 0]]],
        ];
    }

    #[DataProvider('unclearResults')]
    public function test_a_game_without_one_winning_and_one_losing_team_is_not_an_upset(array $options): void
    {
        $this->makeUpsetGame($options);

        $this->assertSame([], $this->found());
    }

    public function test_one_won_flag_makes_the_whole_team_the_winner(): void
    {
        $game = $this->makeUpsetGame(['won' => [true, false, false, false]]);

        $this->assertSame([$game->id], $this->found());
        $this->assertCount(2, app(UpsetDetector::class)->teams($game)['winners']);
    }

    public function test_observers_do_not_affect_the_result(): void
    {
        $game = $this->makeUpsetGame(['observers' => ['olive']]);

        $this->assertSame([$game->id], $this->found());
        $teams = app(UpsetDetector::class)->teams($game);
        $this->assertCount(4, $teams['winners']->concat($teams['losers']));
    }

    public static function firstReportAges(): array
    {
        return [
            '1:59' => [119, false],
            '2:00' => [120, true],
            '60:00' => [3600, true],
            '60:01' => [3601, false],
            '1 day' => [86400, false],
            '1 month' => [2592000, false],
        ];
    }

    #[DataProvider('firstReportAges')]
    public function test_only_games_first_reported_two_to_sixty_minutes_ago_are_found(int $age, bool $found): void
    {
        $game = $this->makeUpsetGame(['age' => $age]);

        $this->assertSame($found ? [$game->id] : [], $this->found());
    }

    public function test_a_later_counting_report_can_make_a_game_qualify_within_the_window(): void
    {
        $game = $this->makeUpsetGame(['age' => 1800, 'points' => [60, 60, -50, -50]]);
        $this->assertSame([], $this->found());

        $this->addReport($game);

        $this->assertSame([$game->id], $this->found());
    }

    public function test_a_game_that_qualifies_after_the_window_is_not_found(): void
    {
        $game = $this->makeUpsetGame(['age' => 3660, 'points' => [60, 60, -50, -50]]);

        $this->addReport($game);

        $this->assertSame([], $this->found());
    }

    public function test_an_old_game_reprocessed_now_is_not_found(): void
    {
        $game = $this->makeUpsetGame(['age' => 3 * 86400]);
        $this->addReport($game);
        $this->assertSame([], $this->found());

        // After pruning only the new report is left.
        DB::table('game_reports')->where('game_id', $game->id)->where('best_report', 0)->delete();

        $this->assertSame([], $this->found());
    }

    public function test_a_game_that_already_has_a_row_is_not_found_again(): void
    {
        $game = $this->makeUpsetGame();
        UpsetAlert::create(['game_id' => $game->id]);

        $this->assertSame([], $this->found());
    }

    public function test_a_result_is_settled_one_minute_after_the_counting_report_changed(): void
    {
        $game = $this->makeUpsetGame(['age' => 300]);
        $this->addReport($game, ['age' => 30]);
        $detector = app(UpsetDetector::class);

        $this->assertFalse($detector->isSettled(Game::find($game->id)));

        $this->travel(30)->seconds();

        $this->assertTrue($detector->isSettled(Game::find($game->id)));
    }
}
