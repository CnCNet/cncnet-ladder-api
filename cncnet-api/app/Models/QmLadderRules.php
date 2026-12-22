<?php

namespace App\Models;

use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;

class QmLadderRules extends Model
{
    use HasFactory, LogsActivity;

    // Values of the 'replays' column. Recording and uploading happen for anything above disabled;
    // the tier only decides who may download the resulting file.
    public const REPLAYS_DISABLED = 0;
    public const REPLAYS_TESTERS = 1;
    public const REPLAYS_ALL = 2;

    public function replaysEnabled(): bool
    {
        return (int) $this->replays !== self::REPLAYS_DISABLED;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['*'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = [
        'ladder_id', 'player_count', 'map_vetoes', 'max_difference', 'all_sides',
        'allowed_sides', 'bail_time', 'bail_fps', 'tier2_rating', 'rating_per_second',
        'max_points_difference', 'points_per_second', 'use_elo_points', 'wol_k',
        'upset_k', 'upset_k_loser_multiplier', 'fixed_points', 'no_negative_points',
        'show_map_preview', 'reduce_map_repeats', 'use_ranked_map_picker', 'replays',
        'team_map_unlock_games',
        'restricted_elo_range', 'restricted_assumed_elo'
    ];

    // Ladder API responses serialise the loaded rules; these columns are for admins and matchmaking only.
    protected $hidden = ['restricted_elo_range', 'restricted_assumed_elo', 'team_map_unlock_games'];

    /** Rated games a restricted player needs before their own ELO is trusted when it is above the assumed one. */
    public const RESTRICTED_MIN_RATED_GAMES = 10;

    public static function newDefault($ladderId)
    {
        $rules = new QmLadderRules;

        $rules->ladder_id       = $ladderId;
        $rules->player_count    = 2;
        $rules->map_vetoes      = 1;
        $rules->max_difference  = 200;
        $rules->all_sides       = "";
        $rules->allowed_sides   = "";
        $rules->bail_time       = 30;
        $rules->bail_fps        = 30;
        $rules->tier2_rating    = 0;
        $rules->rating_per_second = 0.75;
        $rules->max_points_difference = 400;
        $rules->points_per_second = 0.5;
        $rules->restricted_elo_range = 0;
        $rules->restricted_assumed_elo = 1100;
        $rules->use_elo_points    = true;
        $rules->wol_k             = 64;
        $rules->upset_k           = 20;
        $rules->upset_k_loser_multiplier = 0.25;
        $rules->fixed_points      = 12;
        $rules->no_negative_points = true;
        $rules->show_map_preview = true;
        $rules->replays = self::REPLAYS_DISABLED;
        $rules->use_ranked_map_picker = false;
        $rules->team_map_unlock_games = 0;
        $rules->reduce_map_repeats = 0; //number of recent maps to exclude from next played game

        return $rules;
    }

    public function getMatchAIAfterSeconds()
    {
        return $this->match_ai_after_seconds;
    }

    public function ladder()
    {
        return $this->belongsTo(Ladder::class);
    }

    // Delete Me
    public function mapPool()
    {
        return $this->ladder->mapPool;
    }

    public function mapPools()
    {
        return $this->hasMany(MapPool::class);
    }

    public function all_sides()
    {
        $raw = $this->id ? (string) $this->all_sides : '';

        if (trim($raw) === '')
        {
            return [];
        }

        $parts = explode(',', $raw);
        $result = [];

        // Make sure to get an int array.
        foreach ($parts as $p)
        {
            $p = trim($p);
            if ($p === '')
            {
                continue; // Do not cast an empty part to 0.
            }
            $result[] = (int) $p;
        }

        return $result;
    }

    public function allowed_sides()
    {
        return explode(',', $this->id ? $this->allowed_sides : "");
    }

    // Delete Me
    public function spawnOptionValues()
    {
        return $this->hasMany(SpawnOptionValue::class);
    }
}
