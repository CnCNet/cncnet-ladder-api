<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Which team ladder map tier alerts a primary account has had on a ladder, so each is sent once.
 */
class TeamMapTierNotice extends Model
{
    protected $fillable = [
        'user_id',
        'ladder_id',
    ];

    protected $casts = [
        'locked_alerted_at' => 'datetime',
        'unlocked_at' => 'datetime',
        'unlocked_alerted_at' => 'datetime',
    ];
}
