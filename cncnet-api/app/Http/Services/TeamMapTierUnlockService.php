<?php

namespace App\Http\Services;

use App\Models\Ladder;
use App\Models\QmMap;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Limits team (2v2) ladder map choice by games played: players with fewer lifetime games than the
 * ladder's unlock threshold only get tier 1 maps. The most restricted player in a match decides.
 */
class TeamMapTierUnlockService
{
    /**
     * Common maps the match players may play on this ladder.
     * Returns $maps unchanged (no queries) when the ladder's threshold is 0 or lower.
     *
     * @param Collection $players match players only (QmQueueEntry, no observers)
     * @param Collection $maps    result of getCommonMapsForPlayers
     */
    public function filterAllowedMaps(Ladder $ladder, Collection $players, Collection $maps): Collection
    {
        $threshold = (int) ($ladder->qmLadderRules?->team_map_unlock_games ?? 0);
        if ($threshold <= 0)
        {
            return $maps;
        }

        $users = $players->map(fn ($e) => $e->qmPlayer?->player?->user)->filter()->values();
        $games = $this->countLifetimeGames($ladder, $users);

        $allUnlocked = true;
        $allAnyMap = true;
        $maxTiers = [];

        foreach ($players as $entry)
        {
            $user = $entry->qmPlayer?->player?->user;
            $settings = $user?->userSettings;
            $playerGames = $user ? ($games[$user->id] ?? 0) : 0;
            $preference = $settings?->team_max_map_tier;
            $playerMax = self::playerMaxTier($playerGames, $threshold, $preference);

            if ($playerGames < $threshold)
            {
                $allUnlocked = false;
            }
            if (!(bool) $settings?->match_any_map)
            {
                $allAnyMap = false;
            }
            $maxTiers[] = $playerMax;

            $name = $entry->qmPlayer?->player?->username ?? 'unknown';
            Log::debug("  Map tiers: {$name} has {$playerGames} games (unlock at {$threshold}), preference "
                . ($preference === null ? 'all maps' : $preference) . ", player max tier "
                . ($playerMax === null ? 'unlimited' : $playerMax));
        }

        if ($allUnlocked && $allAnyMap)
        {
            Log::debug("  Map tiers: restriction skipped (all players unlocked and match_any_map), {$maps->count()} of {$maps->count()} common maps allowed");
            return $maps;
        }

        $limits = array_filter($maxTiers, fn ($t) => $t !== null);
        if (count($limits) === 0)
        {
            Log::debug("  Map tiers: match max tier unlimited, {$maps->count()} of {$maps->count()} common maps allowed");
            return $maps;
        }

        $matchMax = min($limits);
        $allowed = $maps->filter(fn (QmMap $m) => (int) $m->map_tier >= 1 && (int) $m->map_tier <= $matchMax)->values();
        Log::debug("  Map tiers: match max tier {$matchMax}: {$allowed->count()} of {$maps->count()} common maps allowed");

        return $allowed;
    }

    /**
     * Lifetime valid games on $ladder per user id, counted for each user's primary account only.
     * One query for any number of users.
     *
     * @param Collection<User> $users
     * @return array<int, int> user id => games
     */
    public function countLifetimeGames(Ladder $ladder, Collection $users): array
    {
        if ($users->isEmpty())
        {
            return [];
        }

        $primaryOf = $users->mapWithKeys(fn (User $u) => [$u->id => (int) $u->primaryId()]);

        $counts = DB::table('player_game_reports')
            ->join('players', 'players.id', '=', 'player_game_reports.player_id')
            ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
            ->where('players.ladder_id', '=', $ladder->id)
            ->whereIn('players.user_id', $primaryOf->values()->unique()->all())
            ->where('player_game_reports.spectator', '=', 0)
            ->where('game_reports.valid', '=', 1)
            ->where('game_reports.best_report', '=', 1)
            ->groupBy('players.user_id')
            ->select('players.user_id', DB::raw('COUNT(*) as games'))
            ->pluck('games', 'user_id');

        $result = [];
        foreach ($primaryOf as $userId => $primaryId)
        {
            $result[$userId] = (int) ($counts[$primaryId] ?? 0);
        }

        return $result;
    }

    /** Player max tier: 1 while locked, else the preference (1, 2) or null = unlimited. */
    public static function playerMaxTier(int $games, int $threshold, $preference): ?int
    {
        if ($games < $threshold)
        {
            return 1;
        }

        $p = is_numeric($preference) ? (int) $preference : null;

        return in_array($p, [1, 2], true) ? $p : null;
    }
}
