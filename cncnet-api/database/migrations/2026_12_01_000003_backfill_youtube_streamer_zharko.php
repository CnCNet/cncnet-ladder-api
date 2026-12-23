<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Flags Zhasulan as a YouTube streamer and marks his played ra2-2v2 QM rows since the
 * holiday event started. Idempotent; skips safely when the user or ladder is missing.
 */
return new class extends Migration
{
    private const EMAIL = 'zharko_ra2@mail.ru';
    private const YOUTUBE_PROFILE = '@KirovReporting';
    private const LADDER = 'ra2-2v2';
    private const SINCE = '2026-12-01 00:00:00';

    public function up(): void
    {
        $userId = DB::table('users')->where('email', self::EMAIL)->value('id');
        if ($userId === null)
        {
            Log::warning('YouTube streamer backfill: user not found, skipping');
            return;
        }

        DB::table('users')->where('id', $userId)->update([
            'streams_on_youtube' => true,
            'youtube_profile' => self::YOUTUBE_PROFILE,
        ]);

        $ladderId = DB::table('ladders')->where('abbreviation', self::LADDER)->value('id');
        if ($ladderId === null)
        {
            Log::warning('YouTube streamer backfill: ladder not found, skipping row backfill', ['ladder' => self::LADDER]);
            return;
        }

        $updated = DB::table('qm_match_players')
            ->join('players', 'players.id', '=', 'qm_match_players.player_id')
            ->join('qm_matches', 'qm_matches.id', '=', 'qm_match_players.qm_match_id')
            ->where('players.user_id', '=', $userId)
            ->where('qm_match_players.ladder_id', '=', $ladderId)
            ->where('qm_match_players.is_observer', '=', false)
            ->where('qm_matches.created_at', '>=', self::SINCE)
            ->update(['qm_match_players.youtube_live_at_start' => true]);

        Log::info('YouTube streamer backfill: rows marked', ['rows' => $updated]);
    }

    public function down(): void
    {
        // Intentionally a no-op: resetting could clear markers set by live code after deploy.
    }
};
