<?php

namespace Tests\Unit\Services;

use App\Http\Services\TwitchService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TwitchServiceTest extends TestCase
{
    public function test_both_twitch_calls_have_short_timeouts(): void
    {
        config(['services.twitch.client_id' => 'id', 'services.twitch.client_secret' => 'secret']);

        $options = [];
        Http::fake(function ($request, array $requestOptions) use (&$options)
        {
            $options[] = $requestOptions;

            return str_contains($request->url(), 'oauth2/token')
                ? Http::response(['access_token' => 'token'])
                : Http::response(['data' => [['type' => 'live']]]);
        });

        $this->assertTrue((new TwitchService())->isUserLive('streamer'));

        $this->assertCount(2, $options);
        foreach ($options as $option)
        {
            $this->assertSame(1, $option['connect_timeout']);
            $this->assertSame(2, $option['timeout']);
        }
    }

    public function test_token_timeout_counts_as_not_live(): void
    {
        $this->assertNotLiveWhenTimingOut('oauth2/token');
    }

    public function test_stream_timeout_counts_as_not_live(): void
    {
        $this->assertNotLiveWhenTimingOut('helix/streams');
    }

    private function assertNotLiveWhenTimingOut(string $slowPath): void
    {
        config(['services.twitch.client_id' => 'id', 'services.twitch.client_secret' => 'secret']);

        $timedOut = false;
        Http::fake(function ($request) use ($slowPath, &$timedOut)
        {
            if (str_contains($request->url(), $slowPath))
            {
                $timedOut = true;
                throw new ConnectionException('Operation timed out');
            }

            return Http::response(['access_token' => 'token']);
        });

        $this->assertFalse((new TwitchService())->isUserLive('streamer'));
        $this->assertTrue($timedOut);
    }
}
