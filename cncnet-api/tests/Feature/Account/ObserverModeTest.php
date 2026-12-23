<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Auth\JwtAuthHelper;
use Tests\TestCase;

/**
 * FR-022 / FR-023: observer_mode handled by UserSettings::applyObserverMode for both
 * the web settings form (POST /account/settings) and the client API (POST /api/v1/user/preferences).
 */
class ObserverModeTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;
    use JwtAuthHelper;

    private function postWeb(User $user, array $data)
    {
        return $this->actingAs($user)->post('/account/settings', $data);
    }

    private function postApi(User $user, array $data)
    {
        return $this->jwtAuth($user)->postJson('/api/v1/user/preferences', $data);
    }

    public static function entryPoints(): array
    {
        return [
            'web' => ['web'],
            'api' => ['api'],
        ];
    }

    private function send(string $source, User $user, array $data)
    {
        return $source === 'web' ? $this->postWeb($user, $data) : $this->postApi($user, $data);
    }

    /**
     * FR-023: a non-observer cannot set observer_mode.
     */
    #[DataProvider('entryPoints')]
    public function test_non_observer_cannot_set_observer_mode(string $source): void
    {
        $user = $this->makeUser('Normal', User::User);
        $this->makeSettings($user, ['observer_mode' => null]);

        $this->send($source, $user, ['observer_mode' => 'observe_only']);

        $this->assertNull($this->settingsOf($user)->observer_mode);
    }

    /**
     * FR-023: a former observer is reset to null on any save, and the change is logged.
     */
    #[DataProvider('entryPoints')]
    public function test_former_observer_is_reset_and_logged(string $source): void
    {
        Log::spy();

        $user = $this->makeUser('Former', User::User);
        $this->makeSettings($user, ['observer_mode' => 'observe_only']);

        $this->send($source, $user, ['skip_score_screen' => 1]);

        $this->assertNull($this->settingsOf($user)->observer_mode);

        Log::shouldHaveReceived('info')->with('Observer mode changed', Mockery::on(function ($context) use ($user, $source) {
            return $context['user_id'] === $user->id
                && $context['old_value'] === 'observe_only'
                && $context['new_value'] === null
                && $context['source'] === $source;
        }))->once();
    }

    /**
     * FR-023 / FR-019: an observer can store a valid mode, and the change is logged.
     */
    #[DataProvider('entryPoints')]
    public function test_observer_can_set_valid_mode(string $source): void
    {
        Log::spy();

        $user = $this->makeUser('Obs', User::Observer);
        $this->makeSettings($user, ['observer_mode' => 'play']);

        $this->send($source, $user, ['observer_mode' => 'observe_only']);

        $this->assertSame('observe_only', $this->settingsOf($user)->observer_mode);

        Log::shouldHaveReceived('info')->with('Observer mode changed', Mockery::on(function ($context) use ($source) {
            return $context['old_value'] === 'play'
                && $context['new_value'] === 'observe_only'
                && $context['source'] === $source;
        }))->once();
    }

    /**
     * FR-023: absent observer_mode leaves an observer's mode unchanged.
     */
    #[DataProvider('entryPoints')]
    public function test_observer_mode_unchanged_when_absent(string $source): void
    {
        $user = $this->makeUser('Obs', User::Observer);
        $this->makeSettings($user, ['observer_mode' => 'play']);

        $this->send($source, $user, ['is_anonymous' => 1]);

        $this->assertSame('play', $this->settingsOf($user)->observer_mode);
    }

    /**
     * FR-023: an invalid observer_mode leaves an observer's mode unchanged.
     */
    #[DataProvider('entryPoints')]
    public function test_observer_mode_unchanged_when_invalid(string $source): void
    {
        $user = $this->makeUser('Obs', User::Observer);
        $this->makeSettings($user, ['observer_mode' => 'play']);

        $this->send($source, $user, ['observer_mode' => 'bogus']);

        $this->assertSame('play', $this->settingsOf($user)->observer_mode);
    }

    /**
     * FR-022: the client API ignores allow_observers and still applies the other fields.
     */
    public function test_api_ignores_allow_observers(): void
    {
        $user = $this->makeUser('Client', User::User);
        $this->makeSettings($user, ['match_ai' => true]);

        $this->postApi($user, ['allow_observers' => 1, 'match_ai' => 0])->assertOk();

        $this->assertFalse((bool) $this->settingsOf($user)->match_ai);
    }
}
