<?php

namespace Tests\Unit\Services;

use App\Http\Services\TwitchService;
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
}
