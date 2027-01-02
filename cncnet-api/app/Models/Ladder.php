<?php

namespace App\Models;

use App\Helpers\GameHelper;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Ladder extends Model
{
    use HasFactory;
    protected $table = 'ladders';

    const ONE_VS_ONE = '1vs1';
    const TWO_VS_TWO = '2vs2';
    const CLAN_MATCH = 'clan_match';

    public const NICKNAME_MAX_LENGTH = 11;
    public const NICKNAME_MAX_LENGTH_GAMEMD = 19;

    const LADDER_TYPES = [
        Ladder::ONE_VS_ONE, Ladder::TWO_VS_TWO, Ladder::CLAN_MATCH
    ];

    protected $fillable = [
        'name',
        'abbreviation',
        'game',
        'clans_allowed',
        'game_object_schema_id',
        'private',
        'map_pool_id',
    ];

    protected $casts = [
        'match_reports_enabled' => 'boolean',
    ];

    // Kept out of JSON so ladder API responses keep their shape.
    protected $hidden = [
        'match_reports_enabled',
    ];

    /** RA2, YR and Blitz ladders all have game 'yr' and run on gamemd, which fits longer names. */
    public function nicknameMaxLength(): int
    {
        return $this->game === GameHelper::$GAME_YR
            ? self::NICKNAME_MAX_LENGTH_GAMEMD
            : self::NICKNAME_MAX_LENGTH;
    }

    /** Both checks are needed: some clan ladders have only the type set. */
    public function isClanLadder(): bool
    {
        return $this->clans_allowed || $this->ladder_type === self::CLAN_MATCH;
    }

    /** Match reports are switched on and this is not a clan ladder. */
    public function acceptsMatchReports(): bool
    {
        return $this->match_reports_enabled && !$this->isClanLadder();
    }

    public function allowedToView($user)
    {
        if ($this->private == false)
            return true;

        if ($user === null)
            return false;

        if ($user->isGod())
            return true;

        return $user->isLadderAdmin($this) || $user->isLadderMod($this) || $user->isLadderTester($this);
    }

    /**
     * Staff can always download replays. Beyond that the ladder's replay tier decides: testers as
     * well when it is set to testers, anyone signed in when it is set to all.
     */
    public function allowedToDownloadReplays($user)
    {
        if ($user === null)
            return false;

        if ($user->isModerator() || $user->isLadderAdmin($this) || $user->isLadderMod($this))
            return true;

        $tier = (int) optional($this->qmLadderRules)->replays;

        if ($tier === QmLadderRules::REPLAYS_ALL)
            return true;

        return $tier === QmLadderRules::REPLAYS_TESTERS && $user->isLadderTester($this);
    }

    /**
     * The statistics read from a replay: public, signed in or not, when the ladder's replay tier is
     * set to all. Otherwise the same people who may download the replays.
     */
    public function allowedToSeeReplayStats($user)
    {
        if ((int) optional($this->qmLadderRules)->replays === QmLadderRules::REPLAYS_ALL)
            return true;

        return $this->allowedToDownloadReplays($user);
    }

    /**
     * ELO range for flagged players on this 2v2 ladder.
     * 0 means they are locked out, or that this is not a 2v2 ladder.
     */
    public function restrictedEloRange(): int
    {
        if ($this->ladder_type !== self::TWO_VS_TWO)
            return 0;

        return max(0, (int) $this->qmLadderRules?->restricted_elo_range);
    }

    public function isRanked2v2LockedFor(User $user): bool
    {
        return $this->ladder_type === self::TWO_VS_TWO
            && ($user->userSettings?->isRanked2v2Locked() ?? false)
            && $this->restrictedEloRange() === 0;
    }

    public function isRanked2v2RestrictedFor(User $user): bool
    {
        return ($user->userSettings?->isRanked2v2Locked() ?? false)
            && $this->restrictedEloRange() > 0;
    }

    public function currentHistory() : ?LadderHistory
    {
        $start = now()->startOfMonth()->toDateTimeString();
        $end = now()->endOfMonth()->toDateTimeString();

        return LadderHistory::where('ladder_id', '=', $this->id)
            ->where('ladder_history.starts', '=', $start)
            ->where('ladder_history.ends', '=', $end)->first();
    }

    public function latestLeaderboardUrl()
    {
        $history = $this->currentHistory();
        if ($history === null)
        {
            return "/";
        }

        $ladder = $history->ladder;

        return "/ladder/{$history->short}/$ladder->abbreviation";
    }

    /**
     * Returns array of QM ladders user has access to
     * Show private ladders to ladder testers only
     * @param User $user 
     * @return array 
     */
    public static function getAllowedQMLaddersByUser(User $user, bool $onlyReturnPrivateLadders = false)
    {
        $userAllowedLadders = [];

        $ladders = Ladder::all();
        if ($onlyReturnPrivateLadders === true)
        {
            $ladders = Ladder::where("private", true)->get();
        }

        // The ranges are read separately: loading qmLadderRules on the returned models
        // would add the rules to the API response.
        $flagged = $user->userSettings?->isRanked2v2Locked() ?? false;
        // Whole rows on purpose: naming the column would fail between a deploy and its migration.
        $ranges = $flagged ? QmLadderRules::all()->pluck('restricted_elo_range', 'ladder_id') : collect();

        foreach ($ladders as $ladder)
        {
            // Show private ladders to ladder testers only
            if ($ladder->private == true)
            {
                if (!$user->isLadderAdmin($ladder) || !$user->isLadderTester($ladder))
                {
                    continue;
                }
            }

            // Flagged users can only queue on 2v2 ladders which have a restricted ELO range
            if ($flagged && $ladder->ladder_type == Ladder::TWO_VS_TWO && (int) ($ranges[$ladder->id] ?? 0) === 0)
            {
                continue;
            }

            $userAllowedLadders[] = $ladder;
        }

        return $userAllowedLadders;
    }

    # Relationships
    public function qmLadderRules()
    {
        return $this->hasOne(QmLadderRules::class);
    }

    public function sides()
    {
        return $this->hasMany(Side::class);
    }

    public function qmMaps()
    {
        return $this->hasMany(QmMap::class);
    }

    public function current_history() {
        $start = now()->startOfMonth()->toDateTimeString();
        $end = now()->endOfMonth()->toDateTimeString();
        return $this->hasOne(LadderHistory::class)
            ->where('ladder_history.starts', '=', $start)
            ->where('ladder_history.ends', '=', $end);

    }

    public function maps()
    {
        return $this->hasMany(Map::class);
    }

    public function mapPools()
    {
        return $this->hasMany(MapPool::class);
    }

    public function mapPool()
    {
        return $this->belongsTo(MapPool::class);
    }

    public function players()
    {
        return $this->hasMany(Player::class);
    }

    public function allAdmins()
    {
        return $this->hasMany(LadderAdmin::class);
    }

    public function admins()
    {
        return $this->allAdmins()->where('admin', '=', true);
    }

    public function moderators()
    {
        return $this->allAdmins()->where('moderator', '=', true);
    }

    public function testers()
    {
        return $this->allAdmins()->where('tester', '=', true);
    }

    public function alerts()
    {
        return $this->hasMany(LadderAlert::class)->where('expires_at', '>', Carbon::now());
    }

    public function gameObjectSchema()
    {
        return $this->belongsTo(GameObjectSchema::class);
    }

    public function countableGameObjects()
    {
        return $this->hasMany(CountableGameObject::class, 'game_object_schema_id', 'game_object_schema_id');
    }

    public function spawnOptionValues()
    {
        return $this->hasMany(SpawnOptionValue::class);
    }

    public function qmCanceledMatches()
    {
        return $this->hasMany(QmCanceledMatch::class, 'ladder_id');
    }

    public function achievements()
    {
        return $this->hasMany(Achievement::class, 'ladder_id');
    }

    public function recent_matched_players()
    {
        return $this->hasMany(QmMatchPlayer::class)
            ->where('qm_match_players.created_at', '>', Carbon::now()->subHour());
    }

    public function recent_matches()
    {
        return $this->hasMany(QmMatch::class)
            ->where('qm_matches.created_at', '>', Carbon::now()->subHour());
    }

    public function active_matches()
    {
        return $this->hasMany(QmMatch::class)
            ->where('qm_matches.created_at', '>', Carbon::now()->subHour())
            ->where('qm_matches.updated_at', '>', Carbon::now()->subMinutes(2));
    }

    public function past_24_hours_matches()
    {
        return $this->hasMany(QmMatch::class)
            ->where('qm_matches.created_at', '>', Carbon::now()->subHours(24));
    }

    public function current_month_matches()
    {
        return $this->hasMany(QmMatch::class)
            ->where("updated_at", ">", Carbon::now()->startOfMonth())
            ->where("updated_at", "<", Carbon::now()->endOfMonth());
    }

    public function last_month_matches()
    {
        return $this->hasMany(QmMatch::class)
            ->where("updated_at", ">", Carbon::now()->subMonthNoOverflow()->startOfMonth())
            ->where("updated_at", "<", Carbon::now()->subMonthNoOverflow()->endOfMonth());
    }

    public function recent_spawned_matches() {
        return $this->hasMany(QmMatch::class)
            ->where('created_at', '>', Carbon::now()->subMinutes(30))
            ->whereHas('states', function($q) {
                $q->where('state_type_id', 5); // game spawned
            })
            ->whereDoesntHave('states', function ($q) {
                $q->whereIn('state_type_id', [1, 6, 7]); // Finished, GameCrashed, NotReady
            });
    }
}
