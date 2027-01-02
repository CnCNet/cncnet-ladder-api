<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_FORWARDED |
            Request::HEADER_X_FORWARDED_FOR |
            Request::HEADER_X_FORWARDED_HOST |
            Request::HEADER_X_FORWARDED_PROTO |
            Request::HEADER_X_FORWARDED_PORT |
            Request::HEADER_X_FORWARDED_PREFIX |
            Request::HEADER_X_FORWARDED_TRAEFIK
        );
        $middleware->prepend(\App\Http\Middleware\LogSlowRequests::class);

        $middleware->alias([
            'cache.public' => \App\Http\Middleware\CachePublicMiddleware::class,
            'cache.private' => \App\Http\Middleware\CachePrivateMiddleware::class,
            'cache.long.public' => \App\Http\Middleware\CacheLongPublicMiddleware::class,
            'cache.long.private' => \App\Http\Middleware\CacheLongPrivateMiddleware::class,
            'cache.short.public' => \App\Http\Middleware\CacheShortPublic::class,
            'cache.ultra.public' => \App\Http\Middleware\CacheUltraShortPublic::class,

            'restrict' => \App\Http\Middleware\Restrict::class,
            'group' => \App\Http\Middleware\Group::class,
            'event.ladder' => \App\Http\Middleware\ResolveLadderEvent::class,
            'account.not_anonymized' => \App\Http\Middleware\RejectAnonymizedUser::class,
            'no-store' => \App\Http\Middleware\NoStoreResponse::class,
        ]);

        // Runs before the session, CSRF and auth checks, so their error responses get the header too.
        $middleware->prependToPriorityList(
            before: \Illuminate\Cookie\Middleware\EncryptCookies::class,
            prepend: \App\Http\Middleware\NoStoreResponse::class,
        );

        $middleware->web(append: [
            \App\Http\Middleware\RejectAnonymizedUser::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->command('prune_logs')
            ->daily();
        $schedule->command('prune_stats')
            ->daily();
        $schedule->command('QmQueueSessions:prune')
            ->daily();
        $schedule->command('update_player_cache')
            ->hourly();
        // $schedule->command('update_clan_cache')
        //     ->hourly();
        $schedule->command('QmMatchPlayers:prune')
            ->monthly();
        $schedule->command('QmMatches:prune')
            ->monthly();
        $schedule->command('GameReports:prune')
            ->monthly();
        // $schedule->command('update_stats_cache')
        //     ->hourly();
        $schedule->command('QmCanceledMatches:prune')
            ->monthly();
        $schedule->command('update_player_ratings')
            ->monthly();

        $schedule->command('clear_inactive_queue_entries')->everyMinute();
        $schedule->command('qm:detect-failed-launches')
            ->everyTenMinutes();

        // Self-service account deletions whose grace period has ended
        $schedule->command('accounts:anonymize-due')
            ->hourly()
            ->withoutOverlapping(30)
            ->onOneServer();

        // Avatar files no user or clan references any more (skips files under 1h old).
        $schedule->command('avatars:prune-orphans')
            ->weeklyOn(1, '12:00') // Mondays 12:00 UTC
            ->withoutOverlapping(60)
            ->onOneServer();

        // Match reports waiting for the Discord forum webhook
        $schedule->command('match-reports:deliver')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();

        // ra2-2v2 upsets for their Discord channel, and removal of overturned ones
        $schedule->command('upset-alerts:deliver')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();

        // Figures of closed map polls, saved before the monthly QM prune removes their data
        $schedule->command('map-polls:save-stats')
            ->everyTenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();

        // Ladder event dashboards: recompute live / pending_final events
        $schedule->command('events:compute')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Names the request in every logged exception. Timeouts have no stack trace, so this is the only
        // clue to what was running. Path only: query strings can hold tokens.
        $exceptions->context(fn () => isset($_SERVER['REQUEST_URI']) ? [
            'method' => $_SERVER['REQUEST_METHOD'] ?? null,
            'path' => strtok($_SERVER['REQUEST_URI'], '?'),
        ] : []);
    })
    ->create();
