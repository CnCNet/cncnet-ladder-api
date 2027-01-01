<?php

namespace App\Http\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TwitchService
{
    // Called while a player waits for a Quick Match response, so a slow Twitch must not hold the worker.
    private const CONNECT_TIMEOUT_SECONDS = 1;
    private const TIMEOUT_SECONDS = 2;

    protected ?string $clientId;
    protected ?string $clientSecret;

    public function __construct()
    {
        $this->clientId = config('services.twitch.client_id');
        $this->clientSecret = config('services.twitch.client_secret');
    }

    protected function getAccessToken(): ?string
    {
        return Cache::remember('twitch_access_token', 3600, function () {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->timeout(self::TIMEOUT_SECONDS)->asForm()->post('https://id.twitch.tv/oauth2/token', [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'grant_type' => 'client_credentials',
            ]);

            if ($response->ok()) {
                return $response->json('access_token');
            }

            return null;
        });
    }

    /**
     * A Twitch timeout counts as not live. Throwing would stop matchmaking for everyone in the match.
     */
    public function isUserLive(string $username): bool
    {
        try
        {
            return $this->fetchIsUserLive($username);
        }
        catch (ConnectionException $e)
        {
            Log::warning('Twitch live check failed', ['twitch_username' => $username, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function fetchIsUserLive(string $username): bool
    {
        if (empty($this->clientId) || empty($this->clientSecret)) {
            return false;
        }

        $token = $this->getAccessToken();

        if (!$token) {
            return false;
        }

        $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->timeout(self::TIMEOUT_SECONDS)->withHeaders([
            'Client-ID' => $this->clientId,
            'Authorization' => 'Bearer ' . $token,
        ])->get('https://api.twitch.tv/helix/streams', [
            'user_login' => $username,
        ]);

        if (!$response->ok()) {
            return false;
        }

        $data = $response->json('data');

        return !empty($data) && $data[0]['type'] === 'live';
    }
}
