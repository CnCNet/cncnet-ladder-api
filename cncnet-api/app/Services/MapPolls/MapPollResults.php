<?php

namespace App\Services\MapPolls;

use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Models\MapPollMap;
use App\Models\MapSideString;
use App\Models\QmMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What moderators see of a poll: totals, comments and Quick Match figures. Nothing returned here
 * says who voted for what.
 */
class MapPollResults
{
    public const SORTS = ['net', 'likes', 'dislikes', 'games', 'veto'];
    public const DEFAULT_SORT = 'net';
    private const CACHE_SECONDS = 600;

    /**
     * One row per poll map. Unknown sorts and directions fall back to net score, highest first.
     *
     * @return Collection of [name, image_url, likes, dislikes, net, games, veto (percent or null)]
     */
    public function rows(MapPoll $poll, string $sort, string $direction): Collection
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : self::DEFAULT_SORT;
        $sign = $direction === 'asc' ? 1 : -1;
        $stats = $this->stats($poll);

        $votes = DB::table('map_poll_votes')
            ->whereIn('map_poll_ballot_id', $this->countedBallots($poll)->pluck('id'))
            ->groupBy('map_poll_map_id')
            ->selectRaw('map_poll_map_id, SUM(is_like) AS likes, COUNT(*) AS total')
            ->get()
            ->keyBy('map_poll_map_id');

        $rows = $poll->maps->map(function (MapPollMap $map) use ($votes, $stats)
        {
            $likes = (int) ($votes[$map->id]->likes ?? 0);
            $dislikes = (int) ($votes[$map->id]->total ?? 0) - $likes;
            $figures = $stats['maps'][$map->id] ?? ['games' => 0, 'vetoes' => 0];

            return [
                'name' => $map->name,
                'image_url' => $map->imageUrl(),
                'likes' => $likes,
                'dislikes' => $dislikes,
                'net' => $likes - $dislikes,
                'games' => $figures['games'],
                'veto' => $stats['entries'] > 0 ? $figures['vetoes'] * 100 / $stats['entries'] : null,
            ];
        });

        return $rows->sort(function (array $a, array $b) use ($sort, $sign)
        {
            // Maps without a veto rate come last in either direction.
            $missing = ($a[$sort] === null) <=> ($b[$sort] === null);

            return $missing
                ?: ($sign * ($a[$sort] <=> $b[$sort]))
                ?: strnatcasecmp($a['name'], $b['name']);
        })->values();
    }

    /** The number of ballots cast. */
    public function turnout(MapPoll $poll): int
    {
        return $this->countedBallots($poll)->count();
    }

    /** Sorted by their text, so the order does not show who wrote them or when. */
    public function comments(MapPoll $poll): Collection
    {
        return $this->countedBallots($poll)
            ->pluck('comment')
            ->filter(fn (?string $comment) => $comment !== null && $comment !== '')
            ->sort(SORT_STRING)
            ->values();
    }

    /**
     * Quick Match figures for the poll's pool: saved ones if there are any, otherwise calculated
     * and cached.
     *
     * @return array [from (?Carbon), until (Carbon), entries, maps (poll map id => [games, vetoes])]
     */
    public function stats(MapPoll $poll): array
    {
        if ($poll->stats_saved_at !== null)
        {
            return [
                'from' => $poll->stats_from,
                'until' => $poll->endedAt(),
                'entries' => (int) $poll->stats_entries,
                'maps' => $poll->maps->mapWithKeys(fn (MapPollMap $map) => [
                    $map->id => ['games' => (int) $map->games_played, 'vetoes' => (int) $map->vetoes],
                ])->all(),
            ];
        }

        return Cache::remember("map-poll:{$poll->id}:stats", self::CACHE_SECONDS, fn () => $this->calculate($poll));
    }

    /** Keeps the figures on the poll, so they survive the pruning of Quick Match data. */
    public function saveStats(MapPoll $poll): void
    {
        $stats = $this->calculate($poll);

        DB::transaction(function () use ($poll, $stats)
        {
            foreach ($poll->maps as $map)
            {
                $map->games_played = $stats['maps'][$map->id]['games'];
                $map->vetoes = $stats['maps'][$map->id]['vetoes'];
                $map->save();
            }

            $poll->stats_from = $stats['from'];
            $poll->stats_entries = $stats['entries'];
            $poll->stats_saved_at = now();
            $poll->save();
        });
    }

    /**
     * One ballot per account group. Accounts linked after both voted count once, with the ballot
     * saved last.
     */
    private function countedBallots(MapPoll $poll): Collection
    {
        return MapPollBallot::join('users', 'users.id', '=', 'map_poll_ballots.primary_user_id')
            ->where('map_poll_ballots.map_poll_id', $poll->id)
            ->orderByDesc('map_poll_ballots.updated_at')
            ->orderByDesc('map_poll_ballots.id')
            ->select('map_poll_ballots.id', 'map_poll_ballots.comment')
            ->selectRaw('COALESCE(users.primary_user_id, users.id) AS group_id')
            ->get()
            ->unique('group_id')
            ->values();
    }

    private function calculate(MapPoll $poll): array
    {
        $until = $poll->endedAt() ?? now();

        // One row per distinct list of map choices, which keeps the result small.
        $choices = DB::table('qm_match_players')
            ->join('qm_matches', 'qm_matches.id', '=', 'qm_match_players.qm_match_id')
            ->join('map_side_strings', 'map_side_strings.id', '=', 'qm_match_players.map_sides_id')
            ->whereIn('qm_matches.qm_map_id', QmMap::where('map_pool_id', $poll->map_pool_id)->select('id'))
            ->where('qm_match_players.is_observer', false)
            ->where('qm_matches.created_at', '<=', $until)
            ->groupBy('qm_match_players.map_sides_id', 'map_side_strings.value')
            ->selectRaw('map_side_strings.value AS choices, COUNT(*) AS entries, MIN(qm_matches.created_at) AS first_at')
            ->get();

        $maps = $poll->maps->mapWithKeys(fn (MapPollMap $map) => [$map->id => ['games' => 0, 'vetoes' => 0]])->all();

        foreach ($choices as $row)
        {
            $byPosition = explode(',', $row->choices);

            foreach ($poll->maps as $map)
            {
                if (isset($byPosition[$map->bit_idx]) && (int) $byPosition[$map->bit_idx] === MapSideString::VETOED)
                {
                    $maps[$map->id]['vetoes'] += (int) $row->entries;
                }
            }
        }

        $from = $choices->isEmpty() ? null : Carbon::parse($choices->min('first_at'));

        // Same period as the veto rate, so the two can be compared.
        if ($from !== null)
        {
            $games = DB::table('games')
                ->whereIn('qm_map_id', $poll->maps->pluck('qm_map_id'))
                ->whereNotNull('game_report_id')
                ->whereBetween('created_at', [$from, $until])
                ->groupBy('qm_map_id')
                ->selectRaw('qm_map_id, COUNT(*) AS games')
                ->pluck('games', 'qm_map_id');

            foreach ($poll->maps as $map)
            {
                $maps[$map->id]['games'] = (int) ($games[$map->qm_map_id] ?? 0);
            }
        }

        return [
            'from' => $from,
            'until' => $until,
            'entries' => (int) $choices->sum('entries'),
            'maps' => $maps,
        ];
    }
}
