<?php

namespace App\Services\MatchReports;

use App\Models\Game;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\Player;
use App\Models\User;

/**
 * Builds the webhook payload for one queued message, within Discord's limits.
 */
class DiscordMatchReportFormatter
{
    private const TITLE_LIMIT = 100;
    private const CONTENT_LIMIT = 2000;
    private const FIELD_LIMIT = 1024;

    public function __construct(private readonly MatchReportService $reports)
    {
    }

    public function payload(MatchReportMessage $message, bool $opensThread): array
    {
        // Nothing may ping anyone, whatever the text says.
        $payload = ['allowed_mentions' => ['parse' => []]];

        if ($message->kind === MatchReportMessage::KIND_WASHED)
        {
            return $payload + ['content' => '✅ Game washed'];
        }

        $report = $message->report;
        $game = $message->thread->game;
        $reporter = $this->reporterName($report, $game);
        $body = $this->escape((string) $message->body);

        // The thread already shows the match and the report, so a follow-up only says who wrote it.
        if ($message->kind === MatchReportMessage::KIND_FOLLOW_UP && !$opensThread)
        {
            return $payload + ['content' => $this->cut("**{$reporter}:** {$body}", self::CONTENT_LIMIT)];
        }

        $history = $game->ladderHistory;
        $reported = $report->reported_player_id ? Player::find($report->reported_player_id)?->username : null;
        $map = $game->qmMap?->description ?? $game->map?->name;

        $players = $this->field('Players', $this->reports->players($game)->map(fn ($name) => $this->escape($name))->implode(', ') ?: 'Unknown');
        $reportedPlayer = $this->field('Reported player', $reported !== null ? $this->escape($reported) : 'Not applicable');
        $tag = $this->field('Tag', $report->tagLabel());
        $by = $this->field('Reporter', $reporter);

        // Another user's report in the same thread repeats only what can differ from the first one.
        $embed = $opensThread
            ? [
                'title' => "Game {$game->id}",
                'url' => route('ladder.game', [$history->short, $history->ladder->abbreviation, $game->id]),
                'fields' => [$players, $reportedPlayer, $this->field('Map', $this->escape((string) $map) ?: 'Unknown'), $tag, $by],
            ]
            : ['title' => 'Another report', 'fields' => [$reportedPlayer, $tag, $by]];

        if ($body !== '')
        {
            // Outside the embed, because the forum's post list only previews plain content.
            $payload['content'] = $this->cut($body, self::CONTENT_LIMIT);
        }
        $payload['embeds'] = [$embed];

        if ($opensThread)
        {
            $subject = $reported ?? "Game {$game->id}";
            $payload['thread_name'] = mb_substr($this->plain("{$subject} - {$report->tagLabel()}"), 0, self::TITLE_LIMIT);

            $tagId = config("services.discord_match_reports.tags.{$report->tag}");
            if ($tagId)
            {
                $payload['applied_tags'] = [(string) $tagId];
            }
        }

        return $payload;
    }

    private function reporterName(MatchReport $report, Game $game): string
    {
        // Returns before any user is loaded, so nothing about an anonymous reporter can leak.
        if ($report->is_anonymous)
        {
            return 'Anonymous';
        }

        $user = User::find($report->user_id);
        if ($alias = $user?->alias())
        {
            return $this->escape($alias);
        }

        // Never the account name or email: fall back to a name the match already shows.
        if ($user !== null)
        {
            $own = Player::whereIn('user_id', $this->reports->groupIds($user))
                ->whereIn('id', $this->reports->players($game)->keys())
                ->orderByRaw('user_id = ? desc', [$user->id])
                ->value('username');

            if ($own !== null)
            {
                return $this->escape($own);
            }
        }

        return "Ladder user #{$report->user_id}";
    }

    private function field(string $name, string $value): array
    {
        return ['name' => $name, 'value' => $this->cut($value, self::FIELD_LIMIT), 'inline' => false];
    }

    /** Cuts escaped text without leaving a lone backslash at the end. */
    private function cut(string $escaped, int $limit): string
    {
        if (mb_strlen($escaped) <= $limit)
        {
            return $escaped;
        }

        $cut = mb_substr($escaped, 0, $limit);
        $trailing = strlen($cut) - strlen(rtrim($cut, '\\'));

        return $trailing % 2 ? substr($cut, 0, -1) : $cut;
    }

    private function plain(string $text): string
    {
        return preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', str_replace("\t", ' ', $text));
    }

    /**
     * Makes user text show literally. Links are left alone so they still work; a link ends at a
     * bracket, so it cannot carry a masked link with it.
     */
    private function escape(string $text): string
    {
        $parts = preg_split('~(https?://[^\s\[\]<>`|*]+)~i', $this->plain($text), -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $i => $part)
        {
            // Odd parts are the captured links.
            if ($i % 2 === 0)
            {
                $part = preg_replace('/[\\\\*_~`|<>\[\]#+\-]/', '\\\\$0', $part);
                // "1." would start a numbered list.
                $parts[$i] = preg_replace('/^(\s*\d+)\./m', '$1\\.', $part);
            }
        }

        return implode('', $parts);
    }
}
