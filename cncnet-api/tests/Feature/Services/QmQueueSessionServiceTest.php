<?php

namespace Tests\Feature\Services;

use App\Http\Services\QmQueueSessionService;
use App\Models\Game;
use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmMatch;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\QmQueueSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;
use Tests\TestCase;

class QmQueueSessionServiceTest extends TestCase
{
    use RefreshDatabase;
    use QmPlayerHelper;

    private Ladder $ladder;
    private Ladder $otherLadder;
    private Carbon $date;
    private int $nextName = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->date = Carbon::create(2024, 4, 20, 12, 0, 0);
        Carbon::setTestNow($this->date);

        $this->ladder = $this->makeLadder();
        $this->otherLadder = $this->makeLadder();
        $this->makeLadderHistory($this->ladder);
        $this->makeLadderHistory($this->otherLadder);
    }

    private function service(): QmQueueSessionService
    {
        return app(QmQueueSessionService::class);
    }

    private function at(int $seconds): Carbon
    {
        return $this->date->copy()->addSeconds($seconds);
    }

    private function player(?User $user = null, ?Ladder $ladder = null): Player
    {
        $name = 'p' . $this->nextName++;

        return $this->makePlayerForLadder($name, $ladder ?? $this->ladder, $user ?? $this->makeUser($name));
    }

    /** A queued player with an open session that started now. */
    private function queue(?User $user = null, ?Ladder $ladder = null): array
    {
        $ladder ??= $this->ladder;
        $player = $this->player($user, $ladder);
        $qmPlayer = $this->makeQmMatchPlayer($player, $ladder);
        $entry = $this->entry($qmPlayer);
        $this->service()->start($player, $qmPlayer, $entry, $ladder);

        return [$player, $qmPlayer, $entry];
    }

    private function entry(QmMatchPlayer $qmPlayer): QmQueueEntry
    {
        $entry = new QmQueueEntry();
        $entry->qm_match_player_id = $qmPlayer->id;
        $entry->ladder_history_id = 1;
        $entry->rating = 1200;
        $entry->points = 50;
        $entry->save();

        return $entry;
    }

    private function sessionOf(QmQueueEntry $entry): QmQueueSession
    {
        return QmQueueSession::where('qm_queue_entry_id', $entry->id)->firstOrFail();
    }

    private function match(array $qmPlayers, ?Ladder $ladder = null): QmMatch
    {
        $ladder ??= $this->ladder;
        $match = $this->makeQmMatch($ladder, $ladder->mapPool->maps()->first());
        foreach ($qmPlayers as $qmPlayer)
        {
            $qmPlayer->qm_match_id = $match->id;
            $qmPlayer->save();
        }

        return $match;
    }

    private function aiMatch(QmMatchPlayer $qmPlayer): QmMatch
    {
        $match = $this->match([$qmPlayer]);
        Game::where('qm_match_id', $match->id)->update(['game_type' => Game::GAME_TYPE_1VS1_AI]);

        return $match;
    }

    /** A session of the same user on another ladder, matched at the given second. */
    private function matchedOnOtherLadder(User $user, int $seconds): void
    {
        $now = Carbon::now();
        Carbon::setTestNow($this->at($seconds));
        [, $qmPlayer, $entry] = $this->queue($user, $this->otherLadder);
        $this->service()->markMatched($this->match([$qmPlayer], $this->otherLadder), [$entry->id]);
        Carbon::setTestNow($now);
    }

    public function test_quit_at_30_seconds_is_a_give_up_and_at_29_is_left_quickly(): void
    {
        [, $early, $earlyEntry] = $this->queue();
        [, $late, $lateEntry] = $this->queue();

        Carbon::setTestNow($this->at(29));
        $this->service()->endByQuit($early);
        Carbon::setTestNow($this->at(30));
        $this->service()->endByQuit($late);

        $session = $this->sessionOf($earlyEntry);
        $this->assertSame(['left_quickly', 'quit', 29], [$session->outcome, $session->exit_type, $session->wait_seconds]);
        $session = $this->sessionOf($lateEntry);
        $this->assertSame(['gave_up', 'quit', 30], [$session->outcome, $session->exit_type, $session->wait_seconds]);
    }

    public function test_inactive_entry_ends_at_its_last_check_in(): void
    {
        [, , $entry] = $this->queue();
        Carbon::setTestNow($this->at(300));
        $entry->touch();
        Carbon::setTestNow($this->at(390));

        $this->service()->endInactive($entry);

        $session = $this->sessionOf($entry);
        $this->assertSame(['gave_up', 'client_gone', 300], [$session->outcome, $session->exit_type, $session->wait_seconds]);
        $this->assertTrue($session->ended_at->equalTo($this->at(300)));
    }

    public function test_match_on_another_ladder_within_60_seconds_before_or_after_is_not_a_give_up(): void
    {
        $before = $this->makeUser('before');
        $after = $this->makeUser('after');
        [, $first, $firstEntry] = $this->queue($before);
        [, , $secondEntry] = $this->queue($after);

        $this->matchedOnOtherLadder($before, 60);
        Carbon::setTestNow($this->at(120));
        $this->service()->endByQuit($first);

        // last check-in at 120, matched elsewhere at 180, pruned later
        $secondEntry->touch();
        $this->matchedOnOtherLadder($after, 180);
        Carbon::setTestNow($this->at(240));
        $this->service()->endInactive($secondEntry);

        $this->assertSame('matched_elsewhere', $this->sessionOf($firstEntry)->outcome);
        $this->assertSame('matched_elsewhere', $this->sessionOf($secondEntry)->outcome);
    }

    public function test_match_on_another_ladder_61_seconds_away_does_not_count(): void
    {
        $user = $this->makeUser('gap');
        [, $qmPlayer, $entry] = $this->queue($user);
        $this->matchedOnOtherLadder($user, 59);

        Carbon::setTestNow($this->at(120));
        $this->service()->endByQuit($qmPlayer);

        $this->assertSame('gave_up', $this->sessionOf($entry)->outcome);
    }

    public function test_short_session_with_a_match_on_another_ladder_is_matched_elsewhere(): void
    {
        $user = $this->makeUser('short');
        [, $qmPlayer, $entry] = $this->queue($user);
        $this->matchedOnOtherLadder($user, 5);

        Carbon::setTestNow($this->at(10));
        $this->service()->endByQuit($qmPlayer);

        $this->assertSame('matched_elsewhere', $this->sessionOf($entry)->outcome);
    }

    public function test_ended_session_is_not_changed_by_a_later_quit_or_prune(): void
    {
        [, $matched, $matchedEntry] = $this->queue();
        [, $quit, $quitEntry] = $this->queue();
        Carbon::setTestNow($this->at(40));
        $this->service()->markMatched($this->match([$matched]), [$matchedEntry->id]);
        $this->service()->endByQuit($quit);
        $before = [$this->sessionOf($matchedEntry)->toArray(), $this->sessionOf($quitEntry)->toArray()];

        Carbon::setTestNow($this->at(100));
        foreach ([[$matched, $matchedEntry], [$quit, $quitEntry]] as [$qmPlayer, $entry])
        {
            $qmPlayer->qm_match_id = null;
            $this->service()->endByQuit($qmPlayer);
            $entry->touch();
            $this->service()->endInactive($entry);
            $this->service()->endRemoved([$entry->id]);
        }

        $this->assertSame($before, [$this->sessionOf($matchedEntry)->toArray(), $this->sessionOf($quitEntry)->toArray()]);
    }

    public function test_match_replaces_an_unmatched_outcome_and_clears_the_exit_type(): void
    {
        $user = $this->makeUser('elsewhere');
        [, $gaveUp, $gaveUpEntry] = $this->queue();
        [, $quick, $quickEntry] = $this->queue();
        [, $elsewhere, $elsewhereEntry] = $this->queue($user);
        [, $removed, $removedEntry] = $this->queue();

        Carbon::setTestNow($this->at(10));
        $this->service()->endByQuit($quick);
        $this->matchedOnOtherLadder($user, 100);
        Carbon::setTestNow($this->at(100));
        $this->service()->endByQuit($gaveUp);
        $this->service()->endByQuit($elsewhere);
        $this->service()->endRemoved([$removedEntry->id]);

        Carbon::setTestNow($this->at(45));
        $match = $this->match([$gaveUp, $quick, $elsewhere, $removed]);
        Carbon::setTestNow($this->at(130));
        $entries = [$gaveUpEntry, $quickEntry, $elsewhereEntry, $removedEntry];
        $this->service()->markMatched($match, array_map(fn ($e) => $e->id, $entries));

        foreach ($entries as $entry)
        {
            $session = $this->sessionOf($entry);
            $this->assertSame(['matched', null, 45, $match->id], [$session->outcome, $session->exit_type, $session->wait_seconds, $session->qm_match_id]);
            $this->assertTrue($session->ended_at->equalTo($this->at(45)));
        }
    }

    public function test_match_does_not_replace_an_earlier_match_or_ai_match(): void
    {
        [, $first, $firstEntry] = $this->queue();
        [, $second, $secondEntry] = $this->queue();
        $earlier = $this->match([$first]);
        $this->service()->markMatched($earlier, [$firstEntry->id]);
        $ai = $this->match([$second]);
        $this->service()->markAiMatch($secondEntry->id, $ai);

        Carbon::setTestNow($this->at(50));
        $later = $this->match([$first, $second]);
        $this->service()->markMatched($later, [$firstEntry->id, $secondEntry->id]);

        $this->assertSame(['matched', $earlier->id], [$this->sessionOf($firstEntry)->outcome, $this->sessionOf($firstEntry)->qm_match_id]);
        $this->assertSame(['ai_match', $ai->id], [$this->sessionOf($secondEntry)->outcome, $this->sessionOf($secondEntry)->qm_match_id]);
    }

    public function test_every_way_of_ending_sets_the_end_time_and_the_outcome_together(): void
    {
        [, $quit] = $this->queue();
        [, , $inactive] = $this->queue();
        [, , $stale] = $this->queue();
        [, , $removed] = $this->queue();
        [, $matched, $matchedEntry] = $this->queue();
        [, $ai, $aiEntry] = $this->queue();
        [, , $orphan] = $this->queue();

        $this->service()->endByQuit($quit);
        $this->service()->endInactive($inactive);
        $this->service()->endStale($stale);
        $this->service()->endRemoved([$removed->id]);
        $this->service()->markMatched($this->match([$matched]), [$matchedEntry->id]);
        $this->service()->markAiMatch($aiEntry->id, $this->match([$ai]));
        $this->service()->recordRefused($this->player(), $this->ladder);
        $orphan->delete();
        $this->service()->closeOrphaned();

        $this->assertSame(8, QmQueueSession::count());
        $this->assertSame(0, QmQueueSession::whereNull('ended_at')->orWhereNull('outcome')->orWhereNull('wait_seconds')->count());
    }

    public function test_search_for_orphaned_sessions_uses_the_end_time_index(): void
    {
        $rows = [];
        for ($i = 0; $i < 2000; $i++)
        {
            $ended = $i >= 3;
            $rows[] = [
                'ladder_id' => $this->ladder->id,
                'player_id' => 1,
                'user_id' => 1,
                'qm_queue_entry_id' => $i + 1,
                'joined_at' => $this->date,
                'ended_at' => $ended ? $this->at($i) : null,
                'outcome' => $ended ? 'matched' : null,
            ];
        }
        QmQueueSession::insert($rows);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->service()->closeOrphaned();
        $search = DB::getQueryLog()[0];
        DB::disableQueryLog();

        $this->assertStringContainsString('not exists', $search['query']);
        $plan = collect(DB::select('EXPLAIN ' . $search['query'], $search['bindings']))
            ->firstWhere('table', 'qm_queue_sessions');
        $this->assertSame('qm_queue_sessions_ended_at_index', $plan->key);
    }

    public function test_only_players_placed_in_the_match_are_marked_matched(): void
    {
        [, $placed, $placedEntry] = $this->queue();
        [, , $leftOutEntry] = $this->queue();

        $this->service()->markMatched($this->match([$placed]), [$placedEntry->id, $leftOutEntry->id]);

        $this->assertSame('matched', $this->sessionOf($placedEntry)->outcome);
        $this->assertNull($this->sessionOf($leftOutEntry)->ended_at);
    }

    public function test_second_entry_of_a_matched_player_ends_as_removed(): void
    {
        [$player, $qmPlayer, $entry] = $this->queue();
        $second = $this->entry($qmPlayer);
        $this->service()->start($player, $qmPlayer, $second, $this->ladder);
        $this->service()->markMatched($this->match([$qmPlayer]), [$entry->id]);

        $this->service()->endStale($second->fresh());

        $this->assertSame('matched', $this->sessionOf($entry)->outcome);
        $this->assertSame('removed', $this->sessionOf($second)->outcome);
    }

    public function test_orphaned_session_is_closed_as_matched_or_removed(): void
    {
        [, $matched, $matchedEntry] = $this->queue();
        [, , $goneEntry] = $this->queue();
        $match = $this->match([$matched]);
        $matchedEntry->delete();
        $goneEntry->delete();

        $this->service()->closeOrphaned();

        $this->assertSame(['matched', $match->id], [$this->sessionOf($matchedEntry)->outcome, $this->sessionOf($matchedEntry)->qm_match_id]);
        $this->assertSame('removed', $this->sessionOf($goneEntry)->outcome);
    }

    public function test_orphaned_session_of_an_ai_match_is_closed_as_an_ai_match(): void
    {
        [, $qmPlayer, $entry] = $this->queue();
        $match = $this->aiMatch($qmPlayer);
        $entry->delete();

        $this->service()->closeOrphaned();
        $this->service()->markAiMatch($entry->id, $match);

        $this->assertSame(['ai_match', $match->id], [$this->sessionOf($entry)->outcome, $this->sessionOf($entry)->qm_match_id]);
    }

    public function test_second_entry_of_a_player_in_an_ai_match_ends_as_removed(): void
    {
        [$player, $qmPlayer, $entry] = $this->queue();
        $second = $this->entry($qmPlayer);
        $this->service()->start($player, $qmPlayer, $second, $this->ladder);
        $this->service()->markAiMatch($entry->id, $this->aiMatch($qmPlayer));

        $this->service()->endStale($second->fresh());

        $this->assertSame('ai_match', $this->sessionOf($entry)->outcome);
        $this->assertSame('removed', $this->sessionOf($second)->outcome);
    }

    public function test_active_session_is_not_closed_as_orphaned(): void
    {
        [, , $entry] = $this->queue();

        $this->service()->closeOrphaned();

        $this->assertNull($this->sessionOf($entry)->ended_at);
        $this->assertNull($this->sessionOf($entry)->outcome);
    }

    public function test_reason_is_kept_when_the_session_ends(): void
    {
        [, $quit, $quitEntry] = $this->queue();
        [, $matched, $matchedEntry] = $this->queue();
        $this->service()->recordNoMatchReason($quitEntry->id, 'points_gap');
        $this->service()->recordNoMatchReason($matchedEntry->id, 'points_gap');

        $this->service()->endByQuit($quit);
        $this->service()->markMatched($this->match([$matched]), [$matchedEntry->id]);
        $this->service()->recordNoMatchReason($quitEntry->id, 'no_common_map');

        $this->assertSame('points_gap', $this->sessionOf($quitEntry)->last_no_match_reason);
        $this->assertSame('points_gap', $this->sessionOf($matchedEntry)->last_no_match_reason);
    }

    public function test_database_error_is_logged_and_not_thrown(): void
    {
        [$player, $qmPlayer, $entry] = $this->queue();
        $match = $this->match([$qmPlayer]);
        Log::spy();
        DB::connection()->beforeExecuting(function (string $query)
        {
            if (str_contains($query, 'qm_queue_sessions'))
            {
                throw new \RuntimeException('no table');
            }
        });

        $this->service()->start($player, $qmPlayer, $entry, $this->ladder);
        $this->service()->endByQuit($qmPlayer);
        $this->service()->endInactive($entry);
        $this->service()->endStale($entry);
        $this->service()->endRemoved([$entry->id]);
        $this->service()->markMatched($match, [$entry->id]);
        $this->service()->markAiMatch($entry->id, $match);
        $this->service()->recordNoMatchReason($entry->id, 'points_gap');
        $this->service()->recordRefused($player, $this->ladder);
        $this->service()->closeOrphaned();
        $this->service()->pruneOld();

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'no table'))->times(11);
    }
}
