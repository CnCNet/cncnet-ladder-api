<?php

namespace App\Services\MapPolls;

use App\Models\Ban;
use App\Models\Ladder;
use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Models\PlayerGameReport;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules for opening, closing and voting in map polls.
 */
class MapPollService
{
    public const MAX_LIKES = 10;
    public const MAX_DISLIKES = 10;
    public const MAX_COMMENT = 500;
    public const MIN_GAMES = 5;

    /**
     * Opens a poll holding a copy of the valid maps in the ladder's current pool.
     *
     * @throws MapPollRefused
     */
    public function open(Ladder $ladder, string $title, Carbon $closesAt): MapPoll
    {
        return DB::transaction(function () use ($ladder, $title, $closesAt)
        {
            // The lock stops two admins both passing the open poll check.
            $ladder = Ladder::whereKey($ladder->id)->lockForUpdate()->firstOrFail();

            if ($ladder->isClanLadder())
            {
                throw new MapPollRefused('Clan ladders do not have map polls.');
            }

            if (MapPoll::where('ladder_id', $ladder->id)->open()->exists())
            {
                throw new MapPollRefused('This ladder already has an open poll.');
            }

            $pool = $ladder->mapPool;
            if ($pool === null)
            {
                throw new MapPollRefused('This ladder has no map pool.');
            }

            $qmMaps = $pool->maps()->with('map')->get();
            if ($qmMaps->isEmpty())
            {
                throw new MapPollRefused("This ladder's map pool has no valid maps.");
            }

            $poll = MapPoll::create([
                'ladder_id' => $ladder->id,
                'map_pool_id' => $pool->id,
                'title' => $title,
                'closes_at' => $closesAt,
            ]);

            foreach ($qmMaps as $qmMap)
            {
                $poll->maps()->create([
                    'qm_map_id' => $qmMap->id,
                    'bit_idx' => $qmMap->bit_idx,
                    'name' => $qmMap->description ?: (string) $qmMap->map?->name,
                    'image_path' => $qmMap->map?->image_path ?: null,
                ]);
            }

            return $poll;
        }, 3);
    }

    /** Closes a poll early. False when it is already closed. */
    public function close(MapPoll $poll): bool
    {
        return DB::transaction(function () use ($poll)
        {
            $locked = MapPoll::whereKey($poll->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isOpen())
            {
                return false;
            }

            $locked->closed_at = now();
            $locked->save();

            return true;
        }, 3);
    }

    /** Why this user may not vote in the poll, if they may not. */
    public function refusalReason(MapPoll $poll, User $user): ?MapPollRefused
    {
        if (!$poll->isOpen())
        {
            return new MapPollRefused('This poll has closed.');
        }

        // Read directly: PlayerService's check also sends a verification email.
        if (!$user->email_verified)
        {
            return new MapPollRefused('Verify your email address to vote.');
        }

        // One wording for every ban type, so a shadow ban is not revealed.
        if (Ban::whereIn('user_id', $this->groupIds($user))->where('expires', '>', now())->exists())
        {
            return new MapPollRefused('This account cannot vote in polls.');
        }

        $games = $this->gamesPlayed($poll->ladder, $user);
        if ($games < self::MIN_GAMES)
        {
            return new MapPollRefused('You need ' . self::MIN_GAMES . ' games on this ladder in this month and last month combined to vote. You have ' . $games . '.');
        }

        return null;
    }

    /** Games the user's account group played on the ladder in the current and previous month. */
    public function gamesPlayed(Ladder $ladder, User $user): int
    {
        return PlayerGameReport::join('players', 'players.id', '=', 'player_game_reports.player_id')
            ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
            ->join('games', 'games.id', '=', 'game_reports.game_id')
            ->join('ladder_history', 'ladder_history.id', '=', 'games.ladder_history_id')
            ->whereIn('players.user_id', $this->groupIds($user))
            ->where('players.ladder_id', $ladder->id)
            ->where('ladder_history.ladder_id', $ladder->id)
            ->where('ladder_history.starts', '>=', now()->startOfMonth()->subMonthNoOverflow())
            ->where('ladder_history.starts', '<=', now())
            ->where('player_game_reports.spectator', false)
            ->where('game_reports.valid', true)
            ->where('game_reports.best_report', true)
            ->distinct()
            ->count('games.id');
    }

    /**
     * The account group's most recently saved ballot. The whole group is matched, so the ballot
     * is still found after the primary account changes.
     */
    public function ballotFor(MapPoll $poll, User $user): ?MapPollBallot
    {
        return $this->groupBallots($poll, $user)->first();
    }

    /**
     * Saves the account group's ballot, replacing any earlier one.
     *
     * @param array $likes    ids of the poll's maps
     * @param array $dislikes ids of the poll's maps
     * @throws MapPollRefused
     */
    public function saveBallot(MapPoll $poll, User $user, array $likes, array $dislikes, ?string $comment): MapPollBallot
    {
        return DB::transaction(function () use ($poll, $user, $likes, $dislikes, $comment)
        {
            // Both reads lock, and come first, so later reads see what an earlier submission saved.
            $this->lockGroup($user);

            // Shared, so voters do not block each other while a close waits for them.
            $fresh = MapPoll::whereKey($poll->id)->sharedLock()->firstOrFail();

            if ($refusal = $this->refusalReason($fresh, $user))
            {
                throw $refusal;
            }

            $ballots = $this->groupBallots($fresh, $user);
            $ballot = $ballots->shift() ?? new MapPollBallot(['map_poll_id' => $fresh->id]);

            // Ballots cast before the accounts were linked. Deleted first to free the unique key.
            $ballots->each->delete();

            $ballot->user_id = $user->id;
            $ballot->primary_user_id = $user->primaryId();
            $ballot->comment = $comment;
            $ballot->updated_at = now();
            $ballot->save();

            $ballot->votes()->delete();
            foreach ([[$likes, true], [$dislikes, false]] as [$mapIds, $isLike])
            {
                foreach ($mapIds as $mapId)
                {
                    $ballot->votes()->create(['map_poll_map_id' => (int) $mapId, 'is_like' => $isLike]);
                }
            }

            return $ballot;
        }, 3);
    }

    private function groupBallots(MapPoll $poll, User $user): Collection
    {
        return MapPollBallot::where('map_poll_id', $poll->id)
            ->whereIn('primary_user_id', $this->groupIds($user))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();
    }

    private function groupIds(User $user): Collection
    {
        return $user->collectDuplicates(true)->pluck('id');
    }

    /** Serializes one person's submissions, so double clicks cannot create two ballots. */
    private function lockGroup(User $user): void
    {
        $primaryId = $user->primaryId();

        User::where('primary_user_id', $primaryId)
            ->orWhere('id', $primaryId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }
}
