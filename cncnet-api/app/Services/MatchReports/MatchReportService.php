<?php

namespace App\Services\MatchReports;

use App\Models\Ban;
use App\Models\Game;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\MatchReportThread;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules for reporting a match. Everything here only writes to the database; delivery to Discord
 * happens later.
 */
class MatchReportService
{
    public const MAX_AGE_DAYS = 14;
    public const MAX_REPORTS_PER_DAY = 5;
    public const MAX_MESSAGES_PER_REPORT = 10;

    public function findReportableGame(int $gameId, ?User $user): ?Game
    {
        $game = Game::with('ladderHistory.ladder')->find($gameId);
        $ladder = $game?->ladderHistory?->ladder;

        if ($ladder === null || !$game->game_report_id || !$ladder->acceptsMatchReports() || !$ladder->allowedToView($user))
        {
            return null;
        }

        return $game;
    }

    /** Why this user may neither report the match nor add to a report, if they may not. */
    public function refusalReason(Game $game, User $user): ?MatchReportRefused
    {
        // Read directly: PlayerService's check also sends a verification email.
        if (!$user->email_verified)
        {
            return new MatchReportRefused('Verify your email address to report matches.', 403);
        }

        // One wording for every ban type, so a shadow ban is not revealed.
        if (Ban::whereIn('user_id', $this->groupIds($user))->where('expires', '>', now())->exists())
        {
            return new MatchReportRefused('This account cannot submit match reports.', 403);
        }

        if ($game->created_at->lt(now()->subDays(self::MAX_AGE_DAYS)))
        {
            return new MatchReportRefused('This match is too old to report. Matches can be reported for ' . self::MAX_AGE_DAYS . ' days.', 422);
        }

        return null;
    }

    /** The limit that stops a new report, or a follow-up when the report already exists. */
    public function limitReason(User $user, ?MatchReport $report): ?MatchReportRefused
    {
        if ($report !== null)
        {
            return $report->messages()->count() >= self::MAX_MESSAGES_PER_REPORT
                ? new MatchReportRefused('This report has reached the limit of ' . self::MAX_MESSAGES_PER_REPORT . ' messages.', 429)
                : null;
        }

        $today = MatchReport::whereIn('user_id', $this->groupIds($user))
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        return $today >= self::MAX_REPORTS_PER_DAY
            ? new MatchReportRefused('You have reached the daily limit of ' . self::MAX_REPORTS_PER_DAY . ' match reports.', 429)
            : null;
    }

    public function reportFor(Game $game, User $user): ?MatchReport
    {
        return MatchReport::where('game_id', $game->id)
            ->whereIn('user_id', $this->groupIds($user))
            ->orderBy('id')
            ->first();
    }

    /** The report's forum post, once that report itself has been delivered. */
    public function discordUrl(MatchReport $report): ?string
    {
        $serverId = config('services.discord_match_reports.server_id');
        if (!$serverId)
        {
            return null;
        }

        $threadId = $report->messages()
            ->where('kind', MatchReportMessage::KIND_REPORT)
            ->whereNotNull('posted_at')
            ->first()?->thread?->discord_thread_id;

        return $threadId ? "https://discord.com/channels/{$serverId}/{$threadId}" : null;
    }

    /**
     * Non-spectating players, read across all of the game's results because a washed result has
     * no player rows.
     *
     * @return Collection [player id => username]
     */
    public function players(Game $game): Collection
    {
        return $game->player_game_reports()
            ->join('players', 'players.id', '=', 'player_game_reports.player_id')
            ->where('player_game_reports.spectator', false)
            ->orderBy('player_game_reports.id')
            ->pluck('players.username', 'players.id');
    }

    /**
     * @param array $data reported_player_id, tag, message, anonymous
     * @throws MatchReportRefused
     */
    public function submit(Game $game, User $user, array $data): MatchReport
    {
        return DB::transaction(function () use ($game, $user, $data)
        {
            $this->lockGroup($user);

            if ($refusal = $this->refusalReason($game, $user))
            {
                throw $refusal;
            }

            if ($this->reportFor($game, $user) !== null)
            {
                throw $this->alreadyReported();
            }

            if ($refusal = $this->limitReason($user, null))
            {
                throw $refusal;
            }

            $thread = $this->lockThread($game);

            try
            {
                $report = MatchReport::create([
                    'game_id' => $game->id,
                    'user_id' => $user->id,
                    'primary_user_id' => $user->primaryId(),
                    'reported_player_id' => $data['reported_player_id'] ?? null,
                    'tag' => $data['tag'],
                    'is_anonymous' => (bool) ($data['anonymous'] ?? false),
                ]);
            }
            catch (UniqueConstraintViolationException)
            {
                throw $this->alreadyReported();
            }

            $this->storeMessage($thread->id, $report, MatchReportMessage::KIND_REPORT, $data);

            return $report;
        }, 3);
    }

    /**
     * Anonymity stays as chosen on the report.
     *
     * @param array $data message
     * @throws MatchReportRefused
     */
    public function addMessage(Game $game, User $user, array $data): MatchReportMessage
    {
        return DB::transaction(function () use ($game, $user, $data)
        {
            $this->lockGroup($user);

            if ($refusal = $this->refusalReason($game, $user))
            {
                throw $refusal;
            }

            $report = $this->reportFor($game, $user);
            if ($report === null)
            {
                throw new MatchReportRefused('You have not reported this match.', 404);
            }

            if ($refusal = $this->limitReason($user, $report))
            {
                throw $refusal;
            }

            $thread = MatchReportThread::where('game_id', $game->id)->firstOrFail();

            return $this->storeMessage($thread->id, $report, MatchReportMessage::KIND_FOLLOW_UP, $data);
        }, 3);
    }

    /** Queues a note that a reported match was washed. */
    public function recordWash(Game $game): void
    {
        $thread = MatchReportThread::where('game_id', $game->id)
            ->whereHas('messages', fn ($q) => $q->where('kind', MatchReportMessage::KIND_REPORT))
            ->first();

        if ($thread !== null)
        {
            MatchReportMessage::create([
                'match_report_thread_id' => $thread->id,
                'kind' => MatchReportMessage::KIND_WASHED,
            ]);
        }
    }

    private function storeMessage(int $threadId, MatchReport $report, string $kind, array $data): MatchReportMessage
    {
        return MatchReportMessage::create([
            'match_report_thread_id' => $threadId,
            'match_report_id' => $report->id,
            'kind' => $kind,
            'body' => $data['message'],
        ]);
    }

    private function alreadyReported(): MatchReportRefused
    {
        return new MatchReportRefused('You have already reported this match.', 409);
    }

    public function groupIds(User $user): Collection
    {
        return $user->collectDuplicates(true)->pluck('id');
    }

    /** Serializes one person's submissions, so limits and the duplicate check hold under double clicks. */
    private function lockGroup(User $user): void
    {
        $primaryId = $user->primaryId();

        User::where('primary_user_id', $primaryId)
            ->orWhere('id', $primaryId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    private function lockThread(Game $game): MatchReportThread
    {
        MatchReportThread::query()->insertOrIgnore([
            'game_id' => $game->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A locking read: a plain one could miss a row another transaction has just committed.
        return MatchReportThread::where('game_id', $game->id)->lockForUpdate()->firstOrFail();
    }
}
