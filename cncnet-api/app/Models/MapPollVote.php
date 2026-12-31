<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapPollVote extends Model
{
    public $timestamps = false;

    protected $fillable = ['map_poll_ballot_id', 'map_poll_map_id', 'is_like'];

    protected $casts = [
        'map_poll_map_id' => 'integer',
        'is_like' => 'boolean',
    ];
}
