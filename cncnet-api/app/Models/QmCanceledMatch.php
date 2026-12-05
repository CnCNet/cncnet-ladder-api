<?php namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QmCanceledMatch extends Model {

    public const REASON_PLAYER_CANCELED = 'player_canceled';
    public const REASON_FAILED_LAUNCH = 'failed_launch';
    public const REASON_CONNECTION_FAILED = 'connection_failed';
    public const REASON_LOAD_ABORTED = 'load_aborted';
    public const DETECTOR_REASONS = [
        self::REASON_FAILED_LAUNCH,
        self::REASON_CONNECTION_FAILED,
        self::REASON_LOAD_ABORTED,
    ];

    protected $fillable = [
        'qm_match_id',
        'player_id',
        'ladder_id',
        'map_name',
        'canceled_by_usernames',
        'affected_player_usernames',
        'player_data',
        'reason',
    ];

    protected $casts = [
        'player_data' => 'array',
    ];

    public function qmMatch()
    {
        return $this->belongsTo(QmMatch::class, 'qm_match_id');
    }

    public function player()
    {
        return $this->belongsTo(Player::class, 'player_id');
    }

    public function ladder()
    {
        return $this->belongsTo(Ladder::class, 'ladder_id');
    }

    /**
     * Get CSS color for a C&C player color ID
     * Based on Red Alert 2 / Yuri's Revenge color scheme
     */
    public static function getColorForId($colorId)
    {
        $colors = config('game_colors.ra2_player_colors', []);
        $defaultColor = config('game_colors.default_color', '#FFFFFF');

        return $colors[$colorId] ?? $defaultColor;
    }

    /**
     * Delete the detector-logged rows of a match (false positives once a game report arrives).
     * Player cancellations are kept.
     */
    public static function clearDetectedFailures(int $qmMatchId): int
    {
        return static::where('qm_match_id', $qmMatchId)
            ->whereIn('reason', self::DETECTOR_REASONS)
            ->delete();
    }

    /**
     * @return array{label: string, bg: string, fg: string}
     */
    public static function reasonBadge(?string $reason): array
    {
        return match ($reason) {
            self::REASON_CONNECTION_FAILED => ['label' => 'Connection Failed', 'bg' => '#0dcaf0', 'fg' => '#000'],
            self::REASON_LOAD_ABORTED => ['label' => 'Load Aborted', 'bg' => '#fd7e14', 'fg' => '#000'],
            self::REASON_FAILED_LAUNCH => ['label' => 'Failed Launch', 'bg' => '#ffc107', 'fg' => '#000'],
            default => ['label' => 'Player Canceled', 'bg' => '#dc3545', 'fg' => '#fff'],
        };
    }

    /**
     * Neutral label for a player entry's last reported state, or null for legacy entries
     * that carry no state information.
     */
    public static function stateLabel(array $entry): ?string
    {
        if (!array_key_exists('last_state', $entry))
        {
            return null;
        }

        return match ($entry['last_state']) {
            'Ready' => 'Ready',
            'Reached' => 'Reached',
            'NotReached' => 'Not reached',
            'GameSpawned' => 'Spawned',
            'GameFinished' => isset($entry['exited_after_seconds'])
                ? 'Exited after ' . $entry['exited_after_seconds'] . 's'
                : 'Exited',
            'GameCrashed' => 'Crashed',
            'NotReady' => 'Canceled',
            default => 'No status',
        };
    }
}
