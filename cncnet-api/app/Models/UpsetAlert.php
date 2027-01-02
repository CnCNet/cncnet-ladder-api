<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UpsetAlert extends Model
{
    protected $fillable = ['game_id'];

    protected $casts = [
        'posted_at' => 'datetime',
        'message_deleted_at' => 'datetime',
        'failed_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'attempts' => 'integer',
    ];

    public function game()
    {
        return $this->belongsTo(Game::class);
    }
}
