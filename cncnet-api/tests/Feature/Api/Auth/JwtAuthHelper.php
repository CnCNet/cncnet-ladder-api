<?php

namespace Tests\Feature\Api\Auth;

use App\Models\User;
use Tymon\JWTAuth\Facades\JWTAuth;

trait JwtAuthHelper
{
    public function jwtAuth(User $user) {

        // The app instance persists across requests within a test, so the JWT guard
        // and the tymon.jwt singleton keep the previous request's user and token.
        // Reset both so each request authenticates as the given user.
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        $token = JWTAuth::fromUser($user);

        return $this
            ->withHeaders(['Authorization' => 'Bearer '. $token]);
    }
}