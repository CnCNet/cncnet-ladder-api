<?php

namespace App\Services\UpsetAlerts;

use App\Models\UpsetAlert;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records new upsets, deletes the messages of overturned ones and posts the waiting ones.
 *
 * A game is never posted twice: when it is unknown whether Discord got a post, it is not sent again.
 *
 * The webhook URL is a secret and HTTP exception messages contain it, so stored errors and logs
 * are built only from status codes, Discord's numeric codes, class names and fixed text.
 */
class UpsetAlertDelivery
{
    private const MAX_REQUESTS_PER_RUN = 25;
    private const MAX_SECONDS_PER_RUN = 45;
    private const RECHECK_HOURS = 24;
    private const POST_RETRY_HOURS = 24;
    private const DELETE_RETRY_HOURS = 48;
    private const PAUSE_KEY = 'upset-alerts:paused-until';
    private const NO_ANSWER = 'No answer from Discord; the message may have been posted';

    private Carbon $started;
    private int $requests = 0;
    private int $posted = 0;
    private int $deleted = 0;
    private bool $stopped = false;

    public function __construct(
        private readonly UpsetDetector $detector,
        private readonly DiscordUpsetFormatter $formatter,
    )
    {
    }

    /** @return array{posted: int, deleted: int} */
    public function run(): array
    {
        $this->started = now();
        $this->requests = $this->posted = $this->deleted = 0;
        $this->stopped = false;

        $url = config('services.discord_upsets.webhook_url');
        if ($url)
        {
            // Recorded before sending, so an outage cannot make an upset miss its window.
            $this->record();

            if (!$this->isWebAddress($url))
            {
                // Sending would only fail one waiting upset after another.
                Log::warning('Upset alert webhook URL is not a web address');
            }
            else if ((int) Cache::get(self::PAUSE_KEY) <= now()->timestamp)
            {
                $this->deleteOverturned($url);
                $this->postWaiting($url);
            }
        }

        return ['posted' => $this->posted, 'deleted' => $this->deleted];
    }

    private function isWebAddress(string $url): bool
    {
        return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) && parse_url($url, PHP_URL_HOST);
    }

    private function record(): void
    {
        foreach ($this->detector->newUpsets() as $gameId)
        {
            UpsetAlert::insertOrIgnore(['game_id' => $gameId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function deleteOverturned(string $url): void
    {
        $alerts = UpsetAlert::with(['game.report.playerGameReports', 'game.ladderHistory.ladder'])
            ->whereNotNull('posted_at')
            ->whereNull('message_deleted_at')
            ->whereNull('failed_at')
            // A deletion still being retried is followed past the recheck period.
            ->where(fn ($query) => $query
                ->where('posted_at', '>', now()->subHours(self::RECHECK_HOURS))
                ->orWhereNotNull('next_attempt_at'))
            ->orderBy('id')
            ->get();

        foreach ($alerts as $alert)
        {
            if ($this->stopped)
            {
                return;
            }

            try
            {
                $this->deleteIfOverturned($url, $alert);
            }
            catch (Throwable $e)
            {
                $this->logException($alert, $e);
                $this->retryLater($alert, 'Could not delete the message');
            }
        }
    }

    private function deleteIfOverturned(string $url, UpsetAlert $alert): void
    {
        if ($this->detector->teams($alert->game) !== null)
        {
            $alert->forceFill(['attempts' => 0, 'next_attempt_at' => null, 'last_error' => null]);
            if ($alert->isDirty())
            {
                $alert->save();
            }

            return;
        }

        if (!$this->detector->isSettled($alert->game) || $alert->next_attempt_at?->isFuture())
        {
            return;
        }

        if ($alert->discord_message_id === null)
        {
            $this->fail($alert, 'No Discord message ID');

            return;
        }

        if (!$this->takeRequest())
        {
            return;
        }

        try
        {
            $response = $this->http()->delete("{$url}/messages/{$alert->discord_message_id}");
        }
        // A reset connection is not turned into a ConnectionException by Laravel.
        catch (ConnectionException | TransferException)
        {
            // Safe to repeat, whether or not Discord got it.
            $this->retryLater($alert, 'Could not reach Discord');
            $this->stopped = true;

            return;
        }

        // 10008 is "unknown message": someone already removed it.
        if ($response->successful() || ($response->status() === 404 && (int) $response->json('code') === 10008))
        {
            $alert->forceFill(['message_deleted_at' => now(), 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null])->save();
            $this->deleted++;

            return;
        }

        $this->handleError($alert, $response);
    }

    private function postWaiting(string $url): void
    {
        if ($this->stopped)
        {
            return;
        }

        $alerts = UpsetAlert::with([
            'game.report.playerGameReports.player',
            'game.report.playerGameReports.stats',
            'game.ladderHistory.ladder',
            'game.qmMap.map',
            'game.map',
        ])
            ->whereNull('posted_at')
            ->whereNull('failed_at')
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->get();

        foreach ($alerts as $alert)
        {
            if ($this->stopped)
            {
                return;
            }

            $claimed = false;
            try
            {
                $payload = $this->preparePost($alert);
                if ($payload === null)
                {
                    continue;
                }

                if (!$this->takeRequest())
                {
                    return;
                }

                $claimed = $this->claim($alert);
                if ($claimed)
                {
                    $this->post($url, $alert, $payload);
                }
            }
            catch (Throwable $e)
            {
                $this->logException($alert, $e);

                // Once claimed it may have been sent, so it stays failed.
                if (!$claimed)
                {
                    $this->retryLater($alert, 'Could not build the message');
                }
            }
        }
    }

    /** @return array|null the message to send, null if this alert is not to be sent now */
    private function preparePost(UpsetAlert $alert): ?array
    {
        if ($alert->created_at->lt(now()->subHours(self::POST_RETRY_HOURS)))
        {
            $this->fail($alert, 'Too old to post');

            return null;
        }

        $teams = $this->detector->teams($alert->game);
        if ($teams === null)
        {
            // Nothing was sent, so the game may be recorded again within its window.
            if ($this->detector->isSettled($alert->game))
            {
                $alert->delete();
            }

            return null;
        }

        return $this->formatter->payload($alert->game, $teams);
    }

    /**
     * Marks the alert failed before sending, so that a timeout, a killed process or a failed write
     * never leads to a second post. Any definite answer overwrites this.
     */
    private function claim(UpsetAlert $alert): bool
    {
        $claim = ['failed_at' => now(), 'last_error' => self::NO_ANSWER];

        $claimed = UpsetAlert::whereKey($alert->id)->whereNull('posted_at')->whereNull('failed_at')->update($claim) === 1;
        if ($claimed)
        {
            $alert->forceFill($claim)->syncOriginal();
        }

        return $claimed;
    }

    private function post(string $url, UpsetAlert $alert, array $payload): void
    {
        try
        {
            $response = $this->http()->withQueryParameters(['wait' => 'true'])->post($url, $payload);
        }
        catch (ConnectionException | TransferException $e)
        {
            $this->stopped = true;

            if ($this->neverSent($e))
            {
                $this->retryLater($alert, 'Could not connect to Discord');
            }
            else
            {
                Log::warning('Upset alert got no answer from Discord', ['game_id' => $alert->game_id]);
            }

            return;
        }

        if (!$response->successful())
        {
            $this->handleError($alert, $response);

            return;
        }

        $messageId = $response->json('id');
        $alert->forceFill([
            'discord_message_id' => $messageId === null ? null : (string) $messageId,
            'posted_at' => now(),
            'failed_at' => null,
            'next_attempt_at' => null,
            'attempts' => 0,
            'last_error' => null,
        ])->save();
        $this->posted++;
    }

    private function handleError(UpsetAlert $alert, Response $response): void
    {
        $status = $response->status();
        $code = (int) $response->json('code');
        $detail = " (HTTP {$status}" . ($code ? ", code {$code}" : '') . ')';

        if ($status === 429)
        {
            $seconds = max(1, (int) ceil((float) ($response->json('retry_after') ?? $response->header('Retry-After') ?: 60)));
            Cache::put(self::PAUSE_KEY, now()->timestamp + $seconds, $seconds);
            $alert->forceFill([
                'failed_at' => null,
                'next_attempt_at' => now()->addSeconds($seconds),
                'last_error' => 'Rate limited by Discord' . $detail,
            ])->save();
            $this->stopped = true;

            return;
        }

        // The webhook itself is wrong: keep the alert so fixing the config recovers it.
        $badWebhook = $status === 401
            || ($status === 403 && $code === 50027)
            || ($status === 404 && $code === 10015);

        if ($badWebhook || $status < 400 || $status >= 500)
        {
            $this->retryLater($alert, ($badWebhook ? 'Discord rejected the webhook' : 'Discord server error') . $detail);
            $this->stopped = true;

            return;
        }

        $this->fail($alert, 'Discord refused the request' . $detail);
    }

    /** curl reports how much of the request went out; without that figure, assume it was sent. */
    private function neverSent(ConnectionException|TransferException $e): bool
    {
        $cause = $e instanceof ConnectionException ? $e->getPrevious() : $e;

        return ($cause instanceof ConnectException || $cause instanceof RequestException)
            && ($cause->getHandlerContext()['request_size'] ?? null) === 0;
    }

    private function retryLater(UpsetAlert $alert, string $error): void
    {
        $attempts = $alert->attempts + 1;
        $deadline = $alert->posted_at !== null
            ? $alert->posted_at->copy()->addHours(self::DELETE_RETRY_HOURS)
            : $alert->created_at->copy()->addHours(self::POST_RETRY_HOURS);

        $alert->attempts = $attempts;
        if (now()->gte($deadline))
        {
            $this->fail($alert, $error);

            return;
        }

        $alert->forceFill([
            'failed_at' => null,
            'next_attempt_at' => now()->addMinutes(min(2 ** min($attempts - 1, 6), 60)),
            'last_error' => $error,
        ])->save();

        Log::warning('Upset alert will be retried', ['game_id' => $alert->game_id, 'error' => $error]);
    }

    private function fail(UpsetAlert $alert, string $reason): void
    {
        $alert->forceFill(['failed_at' => now(), 'next_attempt_at' => null, 'last_error' => $reason])->save();

        Log::warning('Upset alert failed', ['game_id' => $alert->game_id, 'error' => $reason]);
    }

    private function logException(UpsetAlert $alert, Throwable $e): void
    {
        Log::error('Upset alert delivery failed', ['game_id' => $alert->game_id, 'exception' => get_class($e)]);
    }

    /** Counts a request against the run's limits; false ends the run. */
    private function takeRequest(): bool
    {
        if ($this->requests >= self::MAX_REQUESTS_PER_RUN || $this->started->diffInSeconds(now()) >= self::MAX_SECONDS_PER_RUN)
        {
            $this->stopped = true;

            return false;
        }

        $this->requests++;

        return true;
    }

    private function http(): PendingRequest
    {
        return Http::connectTimeout(5)->timeout(10);
    }
}
