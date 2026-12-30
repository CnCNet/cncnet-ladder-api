<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The Discord forum post for one match.
 */
class MatchReportThread extends Model
{
    protected $fillable = ['game_id', 'discord_thread_id'];

    public function game()
    {
        return $this->belongsTo(Game::class);
    }

    public function messages()
    {
        return $this->hasMany(MatchReportMessage::class);
    }
}
