<?php

namespace App\Services\MatchReports;

use App\Models\MatchReportMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends pending match report messages to the Discord forum webhook, in order within a match.
 *
 * The webhook URL is a secret and HTTP exception messages contain it, so stored errors and logs
 * are built only from status codes, Discord's numeric codes and fixed text.
 */
class MatchReportDelivery
{
    private const MAX_MESSAGES_PER_RUN = 25;
    private const MAX_SECONDS_PER_RUN = 45;
    private const MAX_ATTEMPTS = 30;
    private const PAUSE_KEY = 'match-reports:paused-until';

    private const SENT = 'sent';
    private const NEXT_THREAD = 'next thread';
    private const STOP = 'stop';

    public function __construct(private readonly DiscordMatchReportFormatter $formatter)
    {
    }

    /** @return int number of messages delivered */
    public function run(): int
    {
        $url = config('services.discord_match_reports.webhook_url');
        if (!$url || (int) Cache::get(self::PAUSE_KEY) > now()->timestamp)
        {
            return 0;
        }

        $threadIds = MatchReportMessage::pending()
            ->groupBy('match_report_thread_id')
            ->orderByRaw('min(id)')
            ->pluck('match_report_thread_id');

        $started = now();
        $requests = 0;
        $delivered = 0;

        foreach ($threadIds as $threadId)
        {
            $ids = MatchReportMessage::pending()->where('match_report_thread_id', $threadId)->orderBy('id')->pluck('id');

            foreach ($ids as $id)
            {
                if ($requests >= self::MAX_MESSAGES_PER_RUN || $started->diffInSeconds(now()) >= self::MAX_SECONDS_PER_RUN)
                {
                    return $delivered;
                }

                // Read again: account erasure may have cancelled it during this run.
                $message = MatchReportMessage::pending()->find($id);
                if ($message === null)
                {
                    continue;
                }

                // Later messages of this match wait behind it.
                if ($message->next_attempt_at?->isFuture())
                {
                    break;
                }

                if ($message->kind === MatchReportMessage::KIND_WASHED && $message->thread->discord_thread_id === null)
                {
                    $this->fail($message, 'No Discord thread');
                    continue;
                }

                $requests++;
                try
                {
                    $outcome = $this->send($url, $message);
                }
                catch (Throwable $e)
                {
                    Log::error('Match report delivery failed', ['message_id' => $id, 'exception' => get_class($e)]);
                    $outcome = self::NEXT_THREAD;
                }

                if ($outcome === self::STOP)
                {
                    return $delivered;
                }
                if ($outcome === self::NEXT_THREAD)
                {
                    break;
                }
                $delivered++;
            }
        }

        return $delivered;
    }

    private function send(string $url, MatchReportMessage $message): string
    {
        $thread = $message->thread;
        $opensThread = $thread->discord_thread_id === null;
        $payload = $this->formatter->payload($message, $opensThread);

        $query = ['wait' => 'true'];
        if (!$opensThread)
        {
            $query['thread_id'] = $thread->discord_thread_id;
        }

        try
        {
            $response = Http::connectTimeout(5)->timeout(10)->withQueryParameters($query)->post($url, $payload);
        }
        catch (ConnectionException)
        {
            $this->retryLater($message, 'Could not connect to Discord');

            return self::STOP;
        }

        if ($response->successful())
        {
            DB::transaction(function () use ($message, $thread, $opensThread, $response)
            {
                if ($opensThread)
                {
                    $thread->update(['discord_thread_id' => $response->json('channel_id')]);
                }
                $message->forceFill(['posted_at' => now(), 'next_attempt_at' => null, 'last_error' => null])->save();
            });

            return self::SENT;
        }

        return $this->handleError($message, $response);
    }

    private function handleError(MatchReportMessage $message, Response $response): string
    {
        $status = $response->status();
        $code = (int) $response->json('code');
        $detail = " (HTTP {$status}" . ($code ? ", code {$code}" : '') . ')';

        if ($status === 429)
        {
            $seconds = max(1, (int) ceil((float) ($response->json('retry_after') ?? $response->header('Retry-After') ?: 60)));
            Cache::put(self::PAUSE_KEY, now()->timestamp + $seconds, $seconds);

            return self::STOP;
        }

        // The webhook itself is wrong: keep the message so fixing the config recovers it.
        $badWebhook = $status === 401
            || ($status === 403 && $code === 50027)
            || ($status === 404 && $code === 10015);

        if ($badWebhook)
        {
            $this->retryLater($message, 'Discord rejected the webhook' . $detail);

            return self::STOP;
        }

        if ($status < 400 || $status >= 500)
        {
            $this->retryLater($message, 'Discord server error' . $detail);

            return self::STOP;
        }

        $reason = match ($code)
        {
            10003 => 'The Discord thread no longer exists',
            160005 => 'The Discord thread is locked',
            40067 => 'The Discord forum requires a tag',
            default => 'Discord refused the message',
        };
        $this->fail($message, $reason . $detail);

        return self::NEXT_THREAD;
    }

    private function retryLater(MatchReportMessage $message, string $error): void
    {
        $attempts = $message->attempts + 1;

        if ($attempts >= self::MAX_ATTEMPTS)
        {
            $message->attempts = $attempts;
            $this->fail($message, $error);

            return;
        }

        $message->forceFill([
            'attempts' => $attempts,
            'next_attempt_at' => now()->addMinutes(min(2 ** ($attempts - 1), 60)),
            'last_error' => $error,
        ])->save();
    }

    private function fail(MatchReportMessage $message, string $reason): void
    {
        $message->forceFill(['failed_at' => now(), 'next_attempt_at' => null, 'last_error' => $reason])->save();
    }
}
