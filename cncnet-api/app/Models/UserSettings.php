<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class UserSettings extends Model
{
    use LogsActivity;

    // Observer mode constants
    const OBSERVER_MODE_PLAY = 'play';
    const OBSERVER_MODE_OBSERVE_ONLY = 'observe_only';
    const OBSERVER_MODE_PLAY_AND_OBSERVE = 'play_and_observe';

    public const OBSERVER_MODES = [
        self::OBSERVER_MODE_PLAY,
        self::OBSERVER_MODE_PLAY_AND_OBSERVE,
        self::OBSERVER_MODE_OBSERVE_ONLY,
    ];

    // Team ladder map preference once unlocked: NULL = all maps.
    public const TEAM_MAP_TIER_OPTIONS = ['' => 'All maps', 1 => 'Tier 1 only', 2 => 'Tiers 1–2'];

    protected static $recordEvents = ['updated'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['unrestricted_2v2', 'is_anonymous', 'other_setting1', 'other_setting2', 'observer_mode', 'disabledPointFilter', 'team_max_map_tier'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = [
        'user_id',
        'disabledPointFilter',
        'skip_score_screen',
        'match_any_map',
        'is_anonymous',
        'match_ai',
        'observer_mode',
    ];

    public function __construct()
    {
        $this->timestamps = false;
        $this->is_anonymous = false;     //by default users will not be anonymous
        $this->disabledPointFilter = false;    //by default point filter will be enabled
        $this->match_ai = true;
    }

    /**
     * True when an admin has set unrestricted_2v2 to false. On each 2v2 ladder this means
     * locked (restricted ELO range 0) or restricted to that range (above 0).
     * An unsaved instance (no row yet) has null and counts as allowed, matching the column default.
     */
    public function isRanked2v2Locked(): bool
    {
        // Migrations run by hand after a deploy. Until then rows still have the old column name,
        // and flagged users must stay flagged.
        $unrestricted = $this->unrestricted_2v2 ?? $this->allow_2v2_ladders;

        return $unrestricted !== null && !$unrestricted;
    }

    /**
     * The preferences API returns this model as JSON, so clients keep getting the old key name.
     */
    public function toArray(): array
    {
        $data = parent::toArray();

        if (array_key_exists('unrestricted_2v2', $data))
        {
            $data['allow_2v2_ladders'] = $data['unrestricted_2v2'];
            unset($data['unrestricted_2v2']);
        }

        return $data;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getMatchAI()
    {
        return $this->match_ai;
    }

    public function getIsAnonymous()
    {
        return $this->is_anonymous == true;
    }

    public function getIsAnonymousForLadderHistory(LadderHistory $history): bool
    {
        // Only anonymous in current month.
        return $this->is_anonymous && $history->isCurrent();
    }

    /**
     * Check if user wants to observe only (never play)
     */
    public function wantsToObserveOnly(): bool
    {
        return $this->observer_mode === self::OBSERVER_MODE_OBSERVE_ONLY;
    }

    /**
     * Check if user wants to play and observe (play first, observe if excluded)
     */
    public function canPlayAndObserve(): bool
    {
        return $this->observer_mode === self::OBSERVER_MODE_PLAY_AND_OBSERVE;
    }

    /**
     * Check if user has any observer mode enabled
     */
    public function hasObserverModeEnabled(): bool
    {
        return in_array($this->observer_mode, [
            self::OBSERVER_MODE_OBSERVE_ONLY,
            self::OBSERVER_MODE_PLAY_AND_OBSERVE
        ]);
    }

    /**
     * Sets observer_mode from a requested value (does not save). Shared by the web form and the client API.
     *
     * - Not an observer (never was, or lost the role): forced to null, whatever was sent.
     * - Observer + valid mode: stored.
     * - Observer + absent/invalid value: unchanged.
     * Changes are logged with the source ('web' or 'api').
     */
    public function applyObserverMode(User $user, ?string $requested, string $source): void
    {
        $old = $this->observer_mode;

        if (!$user->isObserver())
        {
            $new = null;
        }
        elseif ($requested !== null && in_array($requested, self::OBSERVER_MODES, true))
        {
            $new = $requested;
        }
        else
        {
            return;
        }

        if ($old !== $new)
        {
            Log::info('Observer mode changed', [
                'user_id' => $user->id,
                'old_value' => $old,
                'new_value' => $new,
                'source' => $source,
            ]);
        }

        $this->observer_mode = $new;
    }
}
