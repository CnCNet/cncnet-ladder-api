<?php

namespace App\Http\Services;

use App\Models\Player;
use App\Models\QmLadderRules;
use App\Models\QmCanceledMatch;
use App\Models\QmMatch;
use App\Models\QmMatchState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Single writer for qm_canceled_matches. Classifies no-report matches, rebuilds the per-player
 * data shown on the canceled matches page and keeps one row per match.
 */
class QmCanceledMatchService
{
    /**
     * Load the states of the given matches in one query.
     *
     * @return Collection<int, Collection<int, QmMatchState>> keyed by qm_match_id; each state has ->state_name
     */
    public function loadStates(array $qmMatchIds): Collection
    {
        if (empty($qmMatchIds))
        {
            return collect();
        }

        return QmMatchState::whereIn('qm_match_states.qm_match_id', $qmMatchIds)
            ->join('state_types', 'state_types.id', '=', 'qm_match_states.state_type_id')
            ->select('qm_match_states.*', 'state_types.name as state_name')
            ->orderBy('qm_match_states.created_at')
            ->orderBy('qm_match_states.id')
            ->get()
            ->groupBy('qm_match_id');
    }

    /**
     * @return array<int, string> player_id => username
     */
    public function loadUsernames(array $playerIds): array
    {
        if (empty($playerIds))
        {
            return [];
        }

        return Player::whereIn('id', $playerIds)->pluck('username', 'id')->all();
    }

    /**
     * Player ids found in the states that have no qm_match_players row (they quit and were deleted).
     */
    public function recoveredPlayerIds(QmMatch $qmMatch, Collection $states): array
    {
        $known = array_merge(
            $qmMatch->players->pluck('player_id')->all(),
            array_column($qmMatch->roster ?? [], 'player_id')
        );

        return $states->pluck('player_id')->unique()->diff($known)->values()->all();
    }

    /** @var array<int, ?int> ladder_id => QM player count */
    private array $ladderPlayerCounts = [];

    /**
     * Observers from the live players and from the roster (their row may have been deleted).
     * On matches without a roster, quitters who might be observers are treated as such.
     */
    private function observerIds(QmMatch $qmMatch, Collection $states): array
    {
        $fromRoster = collect($qmMatch->roster ?? [])
            ->filter(fn($entry) => !empty($entry['is_observer']))
            ->pluck('player_id')
            ->all();

        return array_values(array_unique(array_merge(
            $qmMatch->players->where('is_observer', true)->pluck('player_id')->all(),
            $fromRoster,
            $this->possibleObserverQuitters($qmMatch, $states)
        )));
    }

    /**
     * Matches created before the roster snapshot have no record of a quitter's observer flag (the
     * qm_match_players row is deleted). A quitter is only kept as a player when the open player slots
     * of the ladder can hold every quitter; otherwise none of them can be told apart from an observer
     * and all are dropped.
     */
    private function possibleObserverQuitters(QmMatch $qmMatch, Collection $states): array
    {
        if ($qmMatch->roster !== null)
        {
            return [];
        }

        $quitters = $states->pluck('player_id')->unique()
            ->diff($qmMatch->players->pluck('player_id'))
            ->values()
            ->all();

        if (empty($quitters))
        {
            return [];
        }

        $playerCount = $this->ladderPlayerCount($qmMatch->ladder_id);
        if ($playerCount === null)
        {
            return $quitters;
        }

        $openSlots = $playerCount - $qmMatch->players->where('is_observer', false)->count();

        return count($quitters) <= $openSlots ? [] : $quitters;
    }

    private function ladderPlayerCount(?int $ladderId): ?int
    {
        if ($ladderId === null)
        {
            return null;
        }

        if (!array_key_exists($ladderId, $this->ladderPlayerCounts))
        {
            $count = QmLadderRules::where('ladder_id', $ladderId)->value('player_count');
            $this->ladderPlayerCounts[$ladderId] = $count === null ? null : (int) $count;
        }

        return $this->ladderPlayerCounts[$ladderId];
    }

    /**
     * Drops the states of known observers.
     */
    private function participantStates(QmMatch $qmMatch, Collection $states): Collection
    {
        $observerIds = $this->observerIds($qmMatch, $states);

        return $states->reject(fn($state) => in_array($state->player_id, $observerIds))->values();
    }

    /**
     * Spawn takes precedence over connection problems; anything else is an unknown launch failure.
     */
    public function classify(QmMatch $qmMatch, Collection $states): string
    {
        $byPlayer = $this->participantStates($qmMatch, $states)
            ->groupBy('player_id')
            ->map(fn($playerStates) => $playerStates->pluck('state_name')->all());

        foreach ($byPlayer as $names)
        {
            if (in_array('GameSpawned', $names, true))
            {
                return QmCanceledMatch::REASON_LOAD_ABORTED;
            }
        }

        foreach ($byPlayer as $names)
        {
            if (in_array('NotReached', $names, true)
                || (in_array('Ready', $names, true) && !in_array('Reached', $names, true)))
            {
                return QmCanceledMatch::REASON_CONNECTION_FAILED;
            }
        }

        return QmCanceledMatch::REASON_FAILED_LAUNCH;
    }

    public function buildPlayerData(QmMatch $qmMatch, Collection $states, array $usernames): array
    {
        $observerIds = $this->observerIds($qmMatch, $states);
        $states = $this->participantStates($qmMatch, $states);
        $statesByPlayer = $states->groupBy('player_id');

        $participants = [];
        $listed = [];

        foreach ($qmMatch->roster ?? [] as $entry)
        {
            $playerId = $entry['player_id'] ?? null;
            if ($playerId === null || in_array($playerId, $observerIds) || in_array($playerId, $listed))
            {
                continue;
            }
            $listed[] = $playerId;
            $participants[] = [
                'player_id' => $playerId,
                'username' => $entry['username'] ?? 'Unknown',
                'color' => $entry['color'] ?? null,
            ];
        }

        foreach ($qmMatch->players->where('is_observer', false)->sortBy('id') as $qmPlayer)
        {
            if (in_array($qmPlayer->player_id, $listed))
            {
                continue;
            }
            $listed[] = $qmPlayer->player_id;
            $participants[] = [
                'player_id' => $qmPlayer->player_id,
                'username' => $qmPlayer->player->username ?? 'Unknown',
                'color' => $qmPlayer->color,
            ];
        }

        $known = array_merge($qmMatch->players->pluck('player_id')->all(), $listed);
        foreach ($states->pluck('player_id')->unique() as $playerId)
        {
            if (in_array($playerId, $known))
            {
                continue;
            }
            $participants[] = [
                'player_id' => $playerId,
                'username' => $usernames[$playerId] ?? 'Unknown',
                'color' => null,
            ];
        }

        $data = [];
        foreach ($participants as $participant)
        {
            $playerStates = $statesByPlayer->get($participant['player_id'], collect());

            $spawned = $playerStates->firstWhere('state_name', 'GameSpawned');
            $spawnedAt = $spawned?->created_at;
            $finished = $playerStates->first(function ($state) use ($spawnedAt) {
                return $state->state_name === 'GameFinished'
                    && ($spawnedAt === null || $state->created_at >= $spawnedAt);
            });
            $finishedAt = $finished?->created_at;

            $exitedAfter = ($spawnedAt && $finishedAt)
                ? max(0, $finishedAt->getTimestamp() - $spawnedAt->getTimestamp())
                : null;

            $data[] = [
                'player_id' => $participant['player_id'],
                'username' => $participant['username'],
                'color' => $participant['color'],
                'last_state' => $playerStates->last()?->state_name,
                'spawned_at' => $spawnedAt?->toIso8601String(),
                'finished_at' => $finishedAt?->toIso8601String(),
                'exited_after_seconds' => $exitedAfter,
            ];
        }

        return $data;
    }

    /**
     * Sets the denormalized attributes on the row without saving it.
     */
    public function applyToRow(QmCanceledMatch $row, QmMatch $qmMatch, array $playerData, array $cancelers, ?string $reason = null): void
    {
        if ($reason !== null)
        {
            $row->reason = $reason;
        }

        $affected = collect($playerData)
            ->pluck('username')
            ->reject(fn($name) => $name === 'Unknown' || in_array($name, $cancelers, true))
            ->values()
            ->all();

        $row->ladder_id = $qmMatch->ladder_id;
        $row->map_name = $this->mapName($qmMatch);
        $row->player_data = $playerData;
        $row->canceled_by_usernames = empty($cancelers) ? null : implode(',', $cancelers);
        $row->affected_player_usernames = implode(',', $affected);
    }

    public function mapName(QmMatch $qmMatch): string
    {
        return $qmMatch->map->description ?? $qmMatch->map->map->name ?? 'Unknown';
    }

    /**
     * Records a NotReady update, keeping a single row per match.
     */
    public function recordPlayerCancel(QmMatch $qmMatch, Player $player): QmCanceledMatch
    {
        return DB::transaction(function () use ($qmMatch, $player) {
            // Serialise writers for this match
            QmMatch::whereKey($qmMatch->id)->lockForUpdate()->first();

            $qmMatch->load(['map.map', 'players.player']);
            $states = $this->loadStates([$qmMatch->id])->get($qmMatch->id, collect());
            $usernames = $this->loadUsernames($this->recoveredPlayerIds($qmMatch, $states));

            // Rows written before one-row-per-match may be duplicated: keep the oldest, merge the
            // cancelers of every player_canceled row into it and delete the rest
            $rows = QmCanceledMatch::where('qm_match_id', $qmMatch->id)->orderBy('id')->get();
            $row = $rows->first() ?? new QmCanceledMatch(['qm_match_id' => $qmMatch->id]);
            $canceledRows = $rows->where('reason', QmCanceledMatch::REASON_PLAYER_CANCELED);

            $cancelers = array_values(array_unique(array_merge(
                $canceledRows
                    ->flatMap(fn($r) => array_filter(explode(',', (string) $r->canceled_by_usernames)))
                    ->all(),
                [$player->username]
            )));
            $row->player_id = $canceledRows->first()->player_id ?? $player->id;

            if ($rows->count() > 1)
            {
                QmCanceledMatch::whereIn('id', $rows->slice(1)->pluck('id'))->delete();
            }

            $this->applyToRow(
                $row,
                $qmMatch,
                $this->buildPlayerData($qmMatch, $states, $usernames),
                $cancelers,
                QmCanceledMatch::REASON_PLAYER_CANCELED
            );
            $row->save();

            return $row;
        });
    }

    /**
     * Logs a no-report match unless the match already has a row. $qmMatch needs map.map and players.player loaded.
     */
    public function recordDetectedFailure(QmMatch $qmMatch, Collection $states, array $usernames): ?QmCanceledMatch
    {
        return DB::transaction(function () use ($qmMatch, $states, $usernames) {
            QmMatch::whereKey($qmMatch->id)->lockForUpdate()->first();

            if (QmCanceledMatch::where('qm_match_id', $qmMatch->id)->exists())
            {
                return null;
            }

            $playerData = $this->buildPlayerData($qmMatch, $states, $usernames);
            $hasUsername = collect($playerData)->contains(fn($entry) => $entry['username'] !== 'Unknown');

            if (!$hasUsername)
            {
                Log::warning("QM Match {$qmMatch->id} has no valid player usernames - skipping");
                return null;
            }

            $row = new QmCanceledMatch(['qm_match_id' => $qmMatch->id]);
            $row->player_id = null;
            $this->applyToRow($row, $qmMatch, $playerData, [], $this->classify($qmMatch, $states));
            $row->save();

            return $row;
        });
    }
}
