<?php

namespace Tests\Feature\UpsetAlerts;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

trait FakesDiscord
{
    /** Responses still to be returned, in order; once empty every request succeeds. */
    private array $responses = [];

    private int $messageId = 100;

    private function fakeDiscord(): void
    {
        Http::fake(function (Request $request)
        {
            $next = array_shift($this->responses);
            if ($next instanceof \Closure)
            {
                return $next($request);
            }
            if ($next !== null)
            {
                return $next;
            }

            return $request->method() === 'DELETE'
                ? Http::response('', 204)
                : Http::response(['id' => (string) ++$this->messageId], 200);
        });
    }

    private function deliver(): void
    {
        $this->assertSame(0, Artisan::call('upset-alerts:deliver'));
    }

    /** @return array<int, string> the HTTP methods sent so far */
    private function methods(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->method())->all();
    }

    /** A failed connection; request_size is 0 when curl sent nothing. */
    private function connectionFailure(int $requestSize): \Closure
    {
        return fn (Request $request) => throw new ConnectException(
            'cURL error for ' . self::WEBHOOK_URL,
            $request->toPsrRequest(),
            null,
            ['request_size' => $requestSize]
        );
    }
}
