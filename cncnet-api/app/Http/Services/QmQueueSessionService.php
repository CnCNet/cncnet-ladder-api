<?php

namespace App\Http\Services;

use App\Models\Game;
use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmMatch;
use App\Models\QmMatchPlayer;
use App\Models\QmQueueEntry;
use App\Models\QmQueueSession;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only writer of qm_queue_sessions.
 *
 * Tracking must never break or change queueing, so every public method swallows and logs its own errors.
 * A session ends once: endings are conditional on ended_at being null, and only a match may replace
 * an unmatched outcome. ended_at and outcome are always written by the same statement.
 */
class QmQueueSessionService
{
    /** Outcomes that a later match replaces. */
    private const UNMATCHED_OUTCOMES = [
        QmQueueSession::GAVE_UP,
        QmQueueSession::LEFT_QUICKLY,
        QmQueueSession::MATCHED_ELSEWHERE,
        QmQueueSession::REMOVED,
    ];

    public function start(Player $player, QmMatchPlayer $qmPlayer, QmQueueEntry $entry, Ladder $ladder): void
    {
        $this->guard('start', function () use ($player, $qmPlayer, $entry, $ladder)
        {
            QmQueueSession::create([
                'ladder_id' => $ladder->id,
                'player_id' => $player->id,
                'user_id' => $player->user_id,
                'qm_queue_entry_id' => $entry->id,
                'qm_match_player_id' => $qmPlayer->id,
                'rating' => $entry->rating,
                'points' => $entry->points,
                'is_observer' => (bool) $qmPlayer->is_observer,
                'is_restricted' => $player->user->userSettings?->isRanked2v2Locked() ?? false,
                'joined_at' => $entry->created_at,
            ]);
        });
    }

    public function endByQuit(QmMatchPlayer $qmPlayer): void
    {
        $this->guard('end by quit', function () use ($qmPlayer)
        {
            $sessions = QmQueueSession::where('qm_match_player_id', $qmPlayer->id)
                ->whereNull('ended_at')
                ->get();

            if ($qmPlayer->qm_match_id !== null)
            {
                $this->endAsPlaced($sessions, $qmPlayer);
                return;
            }

            $now = now();
            foreach ($sessions as $session)
            {
                $this->endUnmatched($session, QmQueueSession::EXIT_QUIT, $now);
            }
        });
    }

    /** For an entry pruned for inactivity: it ended when the client last checked in. */
    public function endInactive(QmQueueEntry $entry): void
    {
        $this->guard('end inactive', function () use ($entry)
        {
            $sessions = $this->openSessionsOfEntry($entry->id);
            if ($sessions->isEmpty())
            {
                return;
            }

            $qmPlayer = $entry->qmPlayer;
            if ($qmPlayer === null)
            {
                $this->closeAsRemoved($sessions->pluck('id')->all());
                return;
            }

            if ($qmPlayer->qm_match_id !== null)
            {
                $this->endAsPlaced($sessions, $qmPlayer);
                return;
            }

            foreach ($sessions as $session)
            {
                $this->endUnmatched($session, QmQueueSession::EXIT_CLIENT_GONE, $entry->updated_at);
            }
        });
    }

    /** For an entry the matchmaking job throws away. */
    public function endStale(QmQueueEntry $entry): void
    {
        $this->guard('end stale', function () use ($entry)
        {
            $sessions = $this->openSessionsOfEntry($entry->id);
            if ($sessions->isEmpty())
            {
                return;
            }

            $qmPlayer = $entry->qmPlayer;
            if ($qmPlayer?->qm_match_id !== null)
            {
                $this->endAsPlaced($sessions, $qmPlayer);
                return;
            }

            $this->closeAsRemoved($sessions->pluck('id')->all());
        });
    }

    public function endRemoved(array $entryIds): void
    {
        $this->guard('end removed', function () use ($entryIds)
        {
            if (empty($entryIds))
            {
                return;
            }

            $this->close(
                QmQueueSession::whereIn('qm_queue_entry_id', $entryIds)->whereNull('ended_at'),
                QmQueueSession::REMOVED,
                now()
            );
        });
    }

    public function markMatched(QmMatch $qmMatch, array $entryIds): void
    {
        $this->guard('mark matched', function () use ($qmMatch, $entryIds)
        {
            // Only players really placed in the match count: match creation can return early.
            $players = QmMatchPlayer::where('qm_match_id', $qmMatch->id)->get(['id', 'is_observer']);
            if ($players->isEmpty())
            {
                return;
            }

            $this->closeAsMatch(
                QmQueueSession::whereIn('qm_queue_entry_id', $entryIds)
                    ->whereIn('qm_match_player_id', $players->pluck('id')),
                QmQueueSession::MATCHED,
                $qmMatch
            );

            $observerIds = $players->where('is_observer', true)->pluck('id');
            if ($observerIds->isNotEmpty())
            {
                QmQueueSession::where('qm_match_id', $qmMatch->id)
                    ->whereIn('qm_match_player_id', $observerIds)
                    ->update(['is_observer' => true]);
            }
        });
    }

    public function markAiMatch(int $entryId, QmMatch $qmMatch): void
    {
        $this->guard('mark AI match', function () use ($entryId, $qmMatch)
        {
            $this->closeAsMatch(
                QmQueueSession::where('qm_queue_entry_id', $entryId),
                QmQueueSession::AI_MATCH,
                $qmMatch
            );
        });
    }

    /** Changes a row only when the reason changes. */
    public function recordNoMatchReason(int $entryId, string $reason): void
    {
        $this->guard('record no match reason', function () use ($entryId, $reason)
        {
            QmQueueSession::where('qm_queue_entry_id', $entryId)
                ->whereNull('ended_at')
                ->where(fn ($q) => $q->whereNull('last_no_match_reason')->orWhere('last_no_match_reason', '!=', $reason))
                ->update(['last_no_match_reason' => $reason]);
        });
    }

    /** At most one row per player and ladder in any 60 minutes. */
    public function recordRefused(Player $player, Ladder $ladder): void
    {
        $this->guard('record refused', function () use ($player, $ladder)
        {
            if (!Cache::add("qm-queue-refused:{$ladder->id}:{$player->id}", true, now()->addHour()))
            {
                return;
            }

            $now = now();
            QmQueueSession::create([
                'ladder_id' => $ladder->id,
                'player_id' => $player->id,
                'user_id' => $player->user_id,
                'is_restricted' => true,
                'joined_at' => $now,
                'ended_at' => $now,
                'wait_seconds' => 0,
                'outcome' => QmQueueSession::REFUSED,
            ]);
        });
    }

    /** Closes open sessions whose queue entry is gone, e.g. because an earlier write failed. */
    public function closeOrphaned(): void
    {
        $this->guard('close orphaned', function ()
        {
            $orphans = QmQueueSession::whereNull('ended_at')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('qm_queue_entries')
                    ->whereColumn('qm_queue_entries.id', 'qm_queue_sessions.qm_queue_entry_id'))
                ->get();

            if ($orphans->isEmpty())
            {
                return;
            }

            $qmPlayers = QmMatchPlayer::whereIn('id', $orphans->pluck('qm_match_player_id'))->get()->keyBy('id');

            foreach ($orphans->groupBy('qm_match_player_id') as $qmPlayerId => $sessions)
            {
                $qmPlayer = $qmPlayers->get($qmPlayerId);
                if ($qmPlayer?->qm_match_id !== null)
                {
                    $this->endAsPlaced($sessions, $qmPlayer);
                    continue;
                }

                $this->closeAsRemoved($sessions->pluck('id')->all());
            }
        });
    }

    public function pruneOld(): void
    {
        $this->guard('prune', function ()
        {
            QmQueueSession::where('joined_at', '<', now()->subDays(QmQueueSession::KEEP_DAYS))->delete();
        });
    }

    private function guard(string $action, \Closure $callback): void
    {
        try
        {
            $callback();
        }
        catch (\Throwable $e)
        {
            Log::warning("QmQueueSessionService: queue session {$action} failed: " . $e->getMessage());
        }
    }

    private function openSessionsOfEntry(int $entryId): Collection
    {
        return QmQueueSession::where('qm_queue_entry_id', $entryId)->whereNull('ended_at')->get();
    }

    /**
     * Ends the open sessions of a player who was placed in a match. Concurrent requests can leave one
     * player with two sessions, and only one of them may count as a match.
     */
    private function endAsPlaced(Collection $sessions, QmMatchPlayer $qmPlayer): void
    {
        if ($sessions->isEmpty())
        {
            return;
        }

        $qmMatch = QmMatch::find($qmPlayer->qm_match_id);
        $alreadyMatched = QmQueueSession::where('qm_match_player_id', $qmPlayer->id)
            ->whereIn('outcome', [QmQueueSession::MATCHED, QmQueueSession::AI_MATCH])
            ->exists();

        if ($qmMatch !== null && !$alreadyMatched)
        {
            $first = $sessions->sortBy('id')->first();
            if ($qmMatch->game?->game_type === Game::GAME_TYPE_1VS1_AI)
            {
                $this->markAiMatch($first->qm_queue_entry_id, $qmMatch);
            }
            else
            {
                $this->markMatched($qmMatch, [$first->qm_queue_entry_id]);
            }
            $sessions = $sessions->reject(fn (QmQueueSession $session) => $session->id === $first->id);
        }

        if ($sessions->isNotEmpty())
        {
            $this->closeAsRemoved($sessions->pluck('id')->all());
        }
    }

    private function endUnmatched(QmQueueSession $session, string $exitType, Carbon $endedAt): void
    {
        $window = QmQueueSession::ELSEWHERE_WINDOW_SECONDS;
        $wait = max(0, (int) $session->joined_at->diffInSeconds($endedAt, false));

        $matchedElsewhere = QmQueueSession::where('user_id', $session->user_id)
            ->whereBetween('ended_at', [$endedAt->copy()->subSeconds($window), $endedAt->copy()->addSeconds($window)])
            ->where('ladder_id', '!=', $session->ladder_id)
            ->where('outcome', QmQueueSession::MATCHED)
            ->exists();

        $outcome = match (true)
        {
            $matchedElsewhere => QmQueueSession::MATCHED_ELSEWHERE,
            $wait < QmQueueSession::QUICK_EXIT_SECONDS => QmQueueSession::LEFT_QUICKLY,
            default => QmQueueSession::GAVE_UP,
        };

        QmQueueSession::where('id', $session->id)
            ->whereNull('ended_at')
            ->update([
                'ended_at' => $endedAt,
                'outcome' => $outcome,
                'exit_type' => $exitType,
                'wait_seconds' => $wait,
            ]);
    }

    private function closeAsRemoved(array $sessionIds): void
    {
        $this->close(
            QmQueueSession::whereIn('id', $sessionIds)->whereNull('ended_at'),
            QmQueueSession::REMOVED,
            now()
        );
    }

    /** Ends open sessions as a match, also replacing an outcome that says they never got one. */
    private function closeAsMatch($query, string $outcome, QmMatch $qmMatch): void
    {
        $query->where(fn ($q) => $q->whereNull('ended_at')->orWhereIn('outcome', self::UNMATCHED_OUTCOMES));

        $this->close($query, $outcome, $qmMatch->created_at, [
            'qm_match_id' => $qmMatch->id,
            'exit_type' => null,
        ]);
    }

    private function close($query, string $outcome, Carbon $endedAt, array $extra = []): void
    {
        $endedAtSql = DB::getPdo()->quote($endedAt->format('Y-m-d H:i:s'));

        $query->update($extra + [
            'ended_at' => $endedAt,
            'outcome' => $outcome,
            'wait_seconds' => DB::raw("GREATEST(0, TIMESTAMPDIFF(SECOND, joined_at, {$endedAtSql}))"),
        ]);
    }
}
