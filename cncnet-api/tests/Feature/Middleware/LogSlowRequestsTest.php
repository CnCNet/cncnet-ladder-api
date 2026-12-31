<?php

namespace Tests\Feature\Middleware;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LogSlowRequestsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/slow', function ()
        {
            usleep(20000);
            return 'ok';
        });
    }

    public function test_slow_request_is_logged_without_its_query_string(): void
    {
        config(['logging.slow_request_seconds' => 0.01]);
        Log::spy();

        $this->get('/_test/slow?token=secret')->assertOk();

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn ($message, $context) => $message === 'Slow request'
                && $context['path'] === '_test/slow'
                && $context['status'] === 200
                && $context['seconds'] >= 0.02
                && !str_contains(json_encode($context), 'secret')
        );
    }

    public function test_fast_request_is_not_logged(): void
    {
        config(['logging.slow_request_seconds' => 5]);
        Log::spy();

        $this->get('/_test/slow')->assertOk();

        Log::shouldNotHaveReceived('warning');
    }

    public function test_zero_turns_logging_off(): void
    {
        config(['logging.slow_request_seconds' => 0]);
        Log::spy();

        $this->get('/_test/slow')->assertOk();

        Log::shouldNotHaveReceived('warning');
    }
}
