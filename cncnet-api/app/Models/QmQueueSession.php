<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One stay in the Quick Match queue. Open while ended_at (and outcome) is null.
 * Written only by QmQueueSessionService.
 */
class QmQueueSession extends Model
{
    public const MATCHED = 'matched';
    public const GAVE_UP = 'gave_up';
    public const LEFT_QUICKLY = 'left_quickly';
    public const MATCHED_ELSEWHERE = 'matched_elsewhere';
    public const AI_MATCH = 'ai_match';
    public const REMOVED = 'removed';
    public const REFUSED = 'refused';

    public const EXIT_QUIT = 'quit';
    public const EXIT_CLIENT_GONE = 'client_gone';

    public const REASON_TOO_FEW_PLAYERS = 'too_few_players';
    public const REASON_LEAGUE_TIER = 'league_tier';
    public const REASON_POINTS_GAP = 'points_gap';
    public const REASON_RESTRICTED_RANGE = 'restricted_range';
    public const REASON_NO_COMMON_MAP = 'no_common_map';
    public const REASON_MAP_TIER_LIMIT = 'map_tier_limit';
    public const REASON_NOT_ENOUGH_CLANS = 'not_enough_clans';

    public const OUTCOME_LABELS = [
        self::MATCHED           => 'Matched',
        self::GAVE_UP           => 'Gave up',
        self::LEFT_QUICKLY      => 'Left quickly',
        self::MATCHED_ELSEWHERE => 'Matched on another ladder',
        self::AI_MATCH          => 'AI match',
        self::REMOVED           => 'Removed',
        self::REFUSED           => 'Refused',
    ];

    public const EXIT_LABELS = [
        self::EXIT_QUIT        => 'Quit',
        self::EXIT_CLIENT_GONE => 'Client gone',
    ];

    public const REASON_LABELS = [
        self::REASON_TOO_FEW_PLAYERS  => 'Too few players',
        self::REASON_LEAGUE_TIER      => 'League tier',
        self::REASON_POINTS_GAP       => 'Points gap',
        self::REASON_RESTRICTED_RANGE => 'Restricted ELO range',
        self::REASON_NO_COMMON_MAP    => 'No common map',
        self::REASON_MAP_TIER_LIMIT   => 'Map tier limit',
        self::REASON_NOT_ENOUGH_CLANS => 'Not enough clans',
    ];

    public const QUICK_EXIT_SECONDS = 30;
    public const ELSEWHERE_WINDOW_SECONDS = 60;
    public const KEEP_DAYS = 90;

    public $timestamps = false;

    protected $table = 'qm_queue_sessions';

    protected $guarded = [];

    protected $casts = [
        'joined_at'     => 'datetime',
        'ended_at'      => 'datetime',
        'is_observer'   => 'boolean',
        'is_restricted' => 'boolean',
    ];

    public function player()
    {
        return $this->belongsTo(Player::class);
    }

    public static function formatWait(?int $seconds): string
    {
        if ($seconds === null)
        {
            return '—';
        }

        if ($seconds < 60)
        {
            return "{$seconds}s";
        }

        if ($seconds < 3600)
        {
            return intdiv($seconds, 60) . 'm ' . ($seconds % 60) . 's';
        }

        return intdiv($seconds, 3600) . 'h ' . intdiv($seconds % 3600, 60) . 'm';
    }
}
