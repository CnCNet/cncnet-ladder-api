<?php

namespace App\Services\UpsetAlerts;

use App\Models\Game;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides which games are upsets. Reads only.
 */
class UpsetDetector
{
    public const LADDER = 'ra2-2v2';
    public const MIN_POINTS = 90;
    public const WAIT_MINUTES = 2;
    public const WINDOW_MINUTES = 60;

    /** @return Collection<int, int> IDs of upsets that have no alert row yet */
    public function newUpsets(): Collection
    {
        $ids = $this->candidates()->pluck('games.id');

        return Game::with(['report.playerGameReports', 'ladderHistory.ladder'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->filter(function (Game $game)
            {
                try
                {
                    return $this->teams($game) !== null;
                }
                catch (Throwable $e)
                {
                    Log::error('Could not check a game for an upset', ['game_id' => $game->id, 'exception' => get_class($e)]);

                    return false;
                }
            })
            ->pluck('id')
            ->values();
    }

    /**
     * Games first reported within the posting window that could be upsets.
     */
    private function candidates()
    {
        $oldest = now()->subMinutes(self::WINDOW_MINUTES);

        // The counting report is never older than the first one, so bounding it by the window loses nothing.
        return DB::table('game_reports')
            ->join('games', 'games.game_report_id', '=', 'game_reports.id')
            ->join('ladder_history', 'ladder_history.id', '=', 'games.ladder_history_id')
            ->join('ladders', 'ladders.id', '=', 'ladder_history.ladder_id')
            ->join('game_reports as all_reports', 'all_reports.game_id', '=', 'games.id')
            ->where('game_reports.valid', true)
            ->where('game_reports.best_report', true)
            ->where('game_reports.created_at', '>=', $oldest)
            ->where('ladders.abbreviation', self::LADDER)
            // Pruning removes old reports, so a reprocessed old game could otherwise look new.
            ->where('games.created_at', '>=', now()->subDay())
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('upset_alerts')->whereColumn('upset_alerts.game_id', 'games.id'))
            ->groupBy('games.id')
            ->havingRaw('min(all_reports.created_at) between ? and ?', [$oldest, now()->subMinutes(self::WAIT_MINUTES)])
            ->select('games.id');
    }

    /**
     * @return array{winners: Collection, losers: Collection}|null the counting report's player rows, null if not an upset
     */
    public function teams(Game $game): ?array
    {
        if ($game->ladderHistory?->ladder?->abbreviation !== self::LADDER || $game->report === null)
        {
            return null;
        }

        $players = $game->report->playerGameReports->where('spectator', false)->sortBy('id')->values();
        if ($players->contains(fn ($player) => (bool) $player->draw))
        {
            return null;
        }

        $teams = $players->groupBy(fn ($player) => $player->team ?? $player->local_team_id);
        [$winning, $losing] = $teams->partition(fn (Collection $team) => $team->contains(fn ($player) => (bool) $player->won));
        if ($teams->count() !== 2 || $winning->count() !== 1)
        {
            return null;
        }

        $winners = $winning->first();
        if ($winners->contains(fn ($player) => $player->points < self::MIN_POINTS))
        {
            return null;
        }

        return ['winners' => $winners, 'losers' => $losing->first()];
    }

    /** Result processing saves its changes one by one, so a fresh change may be half written. */
    public function isSettled(Game $game): bool
    {
        $changed = $game->report?->updated_at;

        return $changed === null || $changed->lte(now()->subMinute());
    }
}
