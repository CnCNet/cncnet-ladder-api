<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** A poll on the maps of a ladder's pool. All times are UTC. */
class MapPoll extends Model
{
    use LogsActivity;

    protected $fillable = ['ladder_id', 'map_pool_id', 'title', 'closes_at'];

    // JSON encoding stores emoji as ASCII escapes, which survive the connection's 3-byte utf8.
    protected $casts = [
        'title' => 'json',
        'closes_at' => 'datetime',
        'closed_at' => 'datetime',
        'stats_from' => 'datetime',
        'stats_entries' => 'integer',
        'stats_saved_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['title', 'ladder_id', 'closes_at', 'closed_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** The ladder's open poll. Null too while the poll tables do not exist yet. */
    public static function openFor(Ladder $ladder): ?MapPoll
    {
        try
        {
            return static::where('ladder_id', $ladder->id)->open()->orderByDesc('id')->first();
        }
        catch (QueryException $e)
        {
            // Checked only after a failure, so the usual case costs one query.
            if (!Schema::hasTable('map_polls'))
            {
                return null;
            }

            throw $e;
        }
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at')->where('closes_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && $this->closes_at->isFuture();
    }

    /** When voting stopped, or null while the poll is open. */
    public function endedAt(): ?Carbon
    {
        if ($this->closed_at !== null)
        {
            return $this->closed_at;
        }

        return $this->closes_at->isFuture() ? null : $this->closes_at;
    }

    public function ladder()
    {
        return $this->belongsTo(Ladder::class);
    }

    public function maps()
    {
        return $this->hasMany(MapPollMap::class)->orderBy('bit_idx')->orderBy('id');
    }

    public function ballots()
    {
        return $this->hasMany(MapPollBallot::class);
    }
}
