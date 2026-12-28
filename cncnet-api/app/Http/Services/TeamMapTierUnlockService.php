<?php

namespace App\Http\Services;

use App\Models\Ladder;
use App\Models\Player;
use App\Models\PlayerAlert;
use App\Models\QmMap;
use App\Models\QmMatchPlayer;
use App\Models\TeamMapTierNotice;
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
     * @param Collection|QmMatchPlayer[] $qmPlayers match players only, no observers
     * @param Collection|QmMap[] $maps maps every player accepts
     */
    public function filterAllowedMaps(Ladder $ladder, Collection $qmPlayers, Collection $maps): Collection
    {
        $threshold = (int) ($ladder->qmLadderRules?->team_map_unlock_games ?? 0);
        if ($threshold <= 0)
        {
            return $maps;
        }

        $users = $qmPlayers->map(fn (QmMatchPlayer $qmPlayer) => $qmPlayer->player?->user)->filter()->values();
        $games = $this->countLifetimeGames($ladder, $users);

        $allUnlocked = true;
        $allAnyMap = true;
        $maxTiers = [];

        foreach ($qmPlayers as $qmPlayer)
        {
            $user = $qmPlayer->player?->user;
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

            $name = $qmPlayer->player?->username ?? 'unknown';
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
     * Lifetime valid games on $ladder per user id, summed over the user's whole account group (primary
     * account and its duplicates), so a veteran who plays on a duplicate is not treated as new.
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

        $primaryIds = $primaryOf->values()->unique()->all();

        $counts = DB::table('player_game_reports')
            ->join('players', 'players.id', '=', 'player_game_reports.player_id')
            ->join('users', 'users.id', '=', 'players.user_id')
            ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
            ->where('players.ladder_id', '=', $ladder->id)
            ->where(fn ($q) => $q->whereIn('users.id', $primaryIds)->orWhereIn('users.primary_user_id', $primaryIds))
            ->where('player_game_reports.spectator', '=', 0)
            ->where('game_reports.valid', '=', 1)
            ->where('game_reports.best_report', '=', 1)
            ->groupBy('primary_id')
            ->select(DB::raw('COALESCE(users.primary_user_id, users.id) as primary_id'), DB::raw('COUNT(*) as games'))
            ->pluck('games', 'primary_id');

        $result = [];
        foreach ($primaryOf as $userId => $primaryId)
        {
            $result[$userId] = (int) ($counts[$primaryId] ?? 0);
        }

        return $result;
    }

    public const ALERT_DAYS = 30;

    /**
     * Tells a player about the map tier lock when they start a queue session on a team ladder:
     * once while locked, and once when they first queue after unlocking (only if they had the
     * locked alert). Tracked per primary account and ladder. Never throws: queueing must go on.
     */
    public function notifyOnQueueStart(Ladder $ladder, Player $player, bool $isObserver = false): void
    {
        try
        {
            $rules = $ladder->qmLadderRules;
            $threshold = (int) ($rules?->team_map_unlock_games ?? 0);
            if ($threshold <= 0 || $ladder->clans_allowed || (int) $rules->player_count !== 4)
            {
                return;
            }

            $user = $player->user;
            if (!$user || $isObserver)
            {
                return;
            }

            $notice = TeamMapTierNotice::firstOrNew([
                'user_id' => (int) $user->primaryId(),
                'ladder_id' => $ladder->id,
            ]);
            if ($notice->unlocked_at !== null)
            {
                return;
            }

            $games = $this->countLifetimeGames($ladder, collect([$user]))[$user->id] ?? 0;

            if ($games < $threshold)
            {
                if ($notice->locked_alerted_at === null)
                {
                    $this->createAlert($player, $this->lockedMessage($ladder, $games, $threshold));
                    $notice->locked_alerted_at = now();
                    $notice->save();
                }
                return;
            }

            $notice->unlocked_at = now();
            if ($notice->locked_alerted_at !== null)
            {
                $this->createAlert($player, $this->unlockedMessage($ladder, $threshold));
                $notice->unlocked_alerted_at = now();
            }
            $notice->save();
        }
        catch (\Throwable $e)
        {
            Log::error('Team map tier alert failed: ' . $e->getMessage(), [
                'player_id' => $player->id,
                'ladder_id' => $ladder->id,
            ]);
        }
    }

    private function createAlert(Player $player, string $message): void
    {
        $alert = new PlayerAlert;
        $alert->player_id = $player->id;
        $alert->message = $message;
        $alert->automated = true;
        $alert->expires_at = now()->addDays(self::ALERT_DAYS);
        $alert->save();
    }

    private function lockedMessage(Ladder $ladder, int $games, int $threshold): string
    {
        $tierOneMaps = $ladder->mapPool
            ? $ladder->mapPool->maps()->where('map_tier', 1)->count()
            : 0;
        $maps = $tierOneMaps > 0 ? "{$tierOneMaps} Tier 1 maps" : 'Tier 1 maps';

        return 'New to ' . e($ladder->name) . "? You'll play on the {$maps} until you've played {$threshold} games"
            . " ({$games}/{$threshold} so far). More maps unlock after that.";
    }

    private function unlockedMessage(Ladder $ladder, int $threshold): string
    {
        return "You've played {$threshold} games on " . e($ladder->name) . ', so all maps are now unlocked.'
            . ' Prefer fewer maps? Choose Tier 1 only or Tiers 1–2 in Account settings → Quick Match → Team Ladder Map Pool.';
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
