<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One account group's votes and comment. Changes are deliberately not written to the activity log,
 * which would name the voter.
 */
class MapPollBallot extends Model
{
    protected $fillable = ['map_poll_id', 'user_id', 'primary_user_id', 'comment'];

    // JSON encoding stores emoji as ASCII escapes, which survive the connection's 3-byte utf8.
    protected $casts = [
        'comment' => 'json',
    ];

    public function votes()
    {
        return $this->hasMany(MapPollVote::class);
    }
}
