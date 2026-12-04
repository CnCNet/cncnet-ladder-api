<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks anonymized accounts out of the web session and JWT-authenticated API routes.
 */
class RejectAnonymizedUser
{
    public function handle(Request $request, Closure $next, string $guard = 'web'): Response
    {
        if ($guard === 'api')
        {
            if (Auth::guard('api')->user()?->isAnonymized())
            {
                return response()->json(['error' => 'account_deleted'], 401);
            }

            return $next($request);
        }

        $webGuard = Auth::guard('web');
        if ($webGuard->check() && $webGuard->user()->isAnonymized())
        {
            $webGuard->logout();
            if ($request->hasSession())
            {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect('/auth/login')->with('error', 'This account has been deleted.');
        }

        return $next($request);
    }
}
