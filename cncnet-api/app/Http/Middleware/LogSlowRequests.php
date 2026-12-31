<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs requests that hold a worker for too long. There are only a few Octane workers, so a handful of
 * slow requests stalls the whole site.
 *
 * A request killed by the execution time limit never gets back here. Its method and path are in the
 * context of the logged error instead (see withExceptions in bootstrap/app.php).
 */
class LogSlowRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $response = $next($request);
        $seconds = microtime(true) - $started;

        $threshold = (float) config('logging.slow_request_seconds');

        if ($threshold > 0 && $seconds >= $threshold)
        {
            // Path only: query strings can hold tokens.
            Log::warning('Slow request', [
                'method' => $request->method(),
                'path' => $request->path(),
                'seconds' => round($seconds, 2),
                'status' => $response->getStatusCode(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 200),
            ]);
        }

        return $response;
    }
}
