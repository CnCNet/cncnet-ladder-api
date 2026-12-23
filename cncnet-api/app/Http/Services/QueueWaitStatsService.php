<?php

namespace App\Http\Services;

use App\Models\Game;
use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmMatch;
use App\Models\QmQueueSession;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** All reads for the queue wait dashboard. */
class QueueWaitStatsService
{
    /** Period to hours. A session belongs to a period by when it ended. */
    public const PERIODS = ['24h' => 24, '7d' => 168, '30d' => 720];
    public const DEFAULT_PERIOD = '24h';

    private const PER_PAGE = 25;
    private const CACHE_SECONDS = 60;
    private const MATCHED_SOON_MINUTES = 10;
    private const ACTIVITY_DAYS = 7;

    /**
     * Period figures. Cached without player names, which are added afterwards so a renamed player
     * never shows under the old name.
     */
    public function summary(Ladder $ladder, string $period): array
    {
        $summary = Cache::remember(
            "queue-wait:{$ladder->id}:{$period}",
            self::CACHE_SECONDS,
            fn () => $this->buildSummary($ladder, $period)
        );

        if (!empty($summary['restricted']['refused']))
        {
            $players = Player::whereIn('id', array_column($summary['restricted']['refused'], 'player_id'))->get()->keyBy('id');
            foreach ($summary['restricted']['refused'] as $i => $row)
            {
                $summary['restricted']['refused'][$i]['player'] = $players->get($row['player_id']);
            }
        }

        return $summary;
    }

    /**
     * Most active ladder first, whatever period the page shows. The sort is stable, so ladders with
     * equal or no activity keep the order they were given in.
     */
    public function sortByActivity(Collection $ladders): Collection
    {
        // one result for every user, so it holds all ladders
        $activity = Cache::remember('queue-wait:activity', self::CACHE_SECONDS, fn () => QmQueueSession::query()
            ->where('joined_at', '>=', now()->subDays(self::ACTIVITY_DAYS))
            ->where('is_observer', false)
            // the null check keeps open sessions, which "!=" alone would drop
            ->where(fn ($q) => $q->whereNull('outcome')->orWhere('outcome', '!=', QmQueueSession::REFUSED))
            ->select('ladder_id', DB::raw('COUNT(*) AS total'))
            ->groupBy('ladder_id')
            ->toBase()
            ->pluck('total', 'ladder_id')
            ->all());

        return $ladders->sortByDesc(fn (Ladder $ladder) => (int) ($activity[$ladder->id] ?? 0))->values();
    }

    /** Open sessions that still have a queue entry, longest wait first. Never cached. */
    public function waitingNow(Ladder $ladder): Collection
    {
        return QmQueueSession::where('ladder_id', $ladder->id)
            ->whereNull('ended_at')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('qm_queue_entries')
                ->whereColumn('qm_queue_entries.id', 'qm_queue_sessions.qm_queue_entry_id'))
            ->with('player')
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get();
    }

    /** The period's matches, newest first, each with the waits of its recorded players. */
    public function recentMatches(Ladder $ladder, string $period): LengthAwarePaginator
    {
        $matches = $this->endedIn($ladder, $period)
            ->where('outcome', QmQueueSession::MATCHED)
            ->select('qm_match_id', DB::raw('MAX(ended_at) AS matched_at'))
            ->groupBy('qm_match_id')
            ->orderByDesc('matched_at')
            ->orderByDesc('qm_match_id')
            ->paginate(self::PER_PAGE, ['*'], 'matches_page');

        $matchIds = $matches->getCollection()->pluck('qm_match_id');

        $sessions = QmQueueSession::where('ladder_id', $ladder->id)
            ->where('outcome', QmQueueSession::MATCHED)
            ->whereIn('qm_match_id', $matchIds)
            ->with('player')
            ->orderByDesc('wait_seconds')
            ->orderBy('id')
            ->get()
            ->groupBy('qm_match_id');

        // the monthly prune deletes old matches, so any of these can be missing
        $qmMatches = QmMatch::with('map')->whereIn('id', $matchIds)->get()->keyBy('id');
        $games = Game::with('ladderHistory.ladder')->whereIn('id', $qmMatches->pluck('game_id')->filter())->get()->keyBy('id');

        return $matches->through(function ($row) use ($sessions, $qmMatches, $games)
        {
            $players = $sessions->get($row->qm_match_id, collect());
            $qmMatch = $qmMatches->get($row->qm_match_id);
            $game = $qmMatch ? $games->get($qmMatch->game_id) : null;
            $history = $game?->ladderHistory;

            return (object) [
                'qm_match_id' => (int) $row->qm_match_id,
                'matched_at' => Carbon::parse($row->matched_at),
                'sessions' => $players,
                'longest_wait' => $players->where('is_observer', false)->max('wait_seconds'),
                'map' => $qmMatch?->map?->description,
                'game_id' => $game?->id,
                'game_url' => $history ? "/ladder/{$history->short}/{$history->ladder->abbreviation}/games/{$game->id}" : null,
            ];
        });
    }

    /** The period's give-ups and quick exits, saying whether the user got a match soon afterwards. */
    public function gaveUp(Ladder $ladder, string $period): LengthAwarePaginator
    {
        $rows = $this->endedIn($ladder, $period)
            ->whereIn('outcome', [QmQueueSession::GAVE_UP, QmQueueSession::LEFT_QUICKLY])
            ->with('player')
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'gaveup_page');

        $page = $rows->getCollection();
        if ($page->isEmpty())
        {
            return $rows;
        }

        $matches = QmQueueSession::whereIn('user_id', $page->pluck('user_id')->unique())
            ->whereBetween('ended_at', [$page->min('ended_at'), $page->max('ended_at')->copy()->addMinutes(self::MATCHED_SOON_MINUTES)])
            ->where('outcome', QmQueueSession::MATCHED)
            ->where('is_observer', false)
            ->get(['user_id', 'ended_at'])
            ->groupBy('user_id');

        foreach ($page as $row)
        {
            $until = $row->ended_at->copy()->addMinutes(self::MATCHED_SOON_MINUTES);
            $row->matched_soon = $matches->get($row->user_id, collect())
                ->contains(fn (QmQueueSession $match) => $match->ended_at->betweenIncluded($row->ended_at, $until));
        }

        return $rows;
    }

    /** Linear interpolation between the two nearest values. */
    public static function percentile(array $sortedWaits, float $fraction): ?float
    {
        if (empty($sortedWaits))
        {
            return null;
        }

        $position = $fraction * (count($sortedWaits) - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        return $sortedWaits[$lower] + ($position - $lower) * ($sortedWaits[$upper] - $sortedWaits[$lower]);
    }

    /** The share of $part in $part + $other; null when there is neither. */
    public static function rate(int $part, int $other): ?float
    {
        return $part + $other === 0 ? null : $part / ($part + $other);
    }

    private function endedIn(Ladder $ladder, string $period)
    {
        $hours = self::PERIODS[$period] ?? self::PERIODS[self::DEFAULT_PERIOD];

        return QmQueueSession::where('ladder_id', $ladder->id)
            ->where('ended_at', '>=', now()->subHours($hours));
    }

    private function buildSummary(Ladder $ladder, string $period): array
    {
        $counts = $this->endedIn($ladder, $period)
            ->where('is_observer', false)
            ->select('outcome', 'is_restricted', DB::raw('COUNT(*) AS total'))
            ->groupBy('outcome', 'is_restricted')
            ->toBase()
            ->get();

        $waits = $this->endedIn($ladder, $period)
            ->where('is_observer', false)
            ->where('outcome', QmQueueSession::MATCHED)
            ->select('wait_seconds', 'is_restricted', DB::raw('HOUR(joined_at) AS hour'))
            ->toBase()
            ->get();

        $outcomes = [];
        foreach (array_keys(QmQueueSession::OUTCOME_LABELS) as $outcome)
        {
            $outcomes[$outcome] = (int) $counts->where('outcome', $outcome)->sum('total');
        }

        $byHour = $waits->groupBy(fn ($row) => (int) $row->hour);
        $hours = [];
        for ($hour = 0; $hour < 24; $hour++)
        {
            $rows = $byHour->get($hour, collect());
            $hours[$hour] = ['matched' => $rows->count()] + $this->waitFigures($rows);
        }

        return [
            'outcomes' => $outcomes,
            'give_up_rate' => self::rate($outcomes[QmQueueSession::GAVE_UP], $outcomes[QmQueueSession::MATCHED]),
            'hours' => $hours,
            'restricted' => $ladder->ladder_type === Ladder::TWO_VS_TWO
                ? $this->restrictedSection($ladder, $period, $counts, $waits)
                : null,
        ] + $this->waitFigures($waits);
    }

    private function waitFigures(Collection $rows): array
    {
        $sorted = $rows->pluck('wait_seconds')->map(fn ($wait) => (int) $wait)->sort()->values()->all();

        return [
            'median' => self::percentile($sorted, 0.5),
            'p90' => self::percentile($sorted, 0.9),
        ];
    }

    /** Restricted players next to everyone else, why they gave up, and who was refused. */
    private function restrictedSection(Ladder $ladder, string $period, Collection $counts, Collection $waits): array
    {
        $groups = [];
        foreach (['restricted' => true, 'others' => false] as $name => $restricted)
        {
            $rows = $counts->filter(fn ($row) => (bool) $row->is_restricted === $restricted);
            $total = fn (string $outcome) => (int) $rows->where('outcome', $outcome)->sum('total');

            $groups[$name] = [
                'attempts' => (int) $rows->where('outcome', '!=', QmQueueSession::REFUSED)->sum('total'),
                'match_rate' => self::rate($total(QmQueueSession::MATCHED), $total(QmQueueSession::GAVE_UP)),
            ] + $this->waitFigures($waits->filter(fn ($row) => (bool) $row->is_restricted === $restricted));
        }

        $reasons = $this->endedIn($ladder, $period)
            ->where('is_observer', false)
            ->where('is_restricted', true)
            ->where('outcome', QmQueueSession::GAVE_UP)
            ->select('last_no_match_reason', DB::raw('COUNT(*) AS total'))
            ->groupBy('last_no_match_reason')
            ->orderByDesc('total')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['reason' => $row->last_no_match_reason, 'total' => (int) $row->total])
            ->all();

        $refused = $this->endedIn($ladder, $period)
            ->where('outcome', QmQueueSession::REFUSED)
            ->select('player_id', DB::raw('COUNT(*) AS total'), DB::raw('MAX(ended_at) AS latest'))
            ->groupBy('player_id')
            ->orderByDesc('latest')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['player_id' => (int) $row->player_id, 'total' => (int) $row->total, 'latest' => $row->latest])
            ->all();

        return $groups + ['reasons' => $reasons, 'refused' => $refused];
    }
}
