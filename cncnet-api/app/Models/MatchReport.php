<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One account group's report on one match.
 */
class MatchReport extends Model
{
    /** Stored key => label, in the order the dialog lists them. */
    public const TAGS = [
        'disconnect_recon' => 'Disconnect/Recon',
        'three_s_game' => '3s Game',
        'stalemate' => 'Stalemate',
        'bad_fps' => 'Bad FPS',
        'griefing' => 'Griefing',
        'bug_abuse' => 'Bug Abuse',
        'chat_abuse' => 'Chat Abuse',
        'others' => 'Others',
        'technical_issues' => 'Technical Issues',
    ];

    protected $fillable = [
        'game_id',
        'user_id',
        'primary_user_id',
        'reported_player_id',
        'tag',
        'is_anonymous',
    ];

    protected $casts = [
        'is_anonymous' => 'boolean',
    ];

    public function tagLabel(): string
    {
        return self::TAGS[$this->tag] ?? $this->tag;
    }

    public function messages()
    {
        return $this->hasMany(MatchReportMessage::class)->orderBy('id');
    }

    public function reportedPlayer()
    {
        return $this->belongsTo(Player::class, 'reported_player_id');
    }
}
