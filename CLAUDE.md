# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

The **CnCNet Ladder API**: a competitive ladder for classic Command & Conquer games (Red Alert, Yuri's Revenge, Tiberian Sun, Dune 2000 and others). It serves the web UI, the REST API used by the Quick Match (QM) client, and the matchmaking and game result processing behind 1v1, 2v2 and clan ladders.

**Stack**: Laravel 11, PHP 8.3, MariaDB, Redis (queues), Bootstrap 5, Vite. Production runs on FrankenPHP (Octane); development uses `php artisan serve`. The Laravel app is in `cncnet-api/`.

## Commands

All PHP, artisan and composer commands must run inside the dev container. They fail on the host.

```bash
# Start the dev environment (the container runs composer install on start)
docker compose -f docker-compose.dev.yml build
docker compose -f docker-compose.dev.yml up -d
docker exec dev_cncnet_ladder_app php artisan key:generate   # first time only
docker exec dev_cncnet_ladder_app php artisan migrate        # or restore a backup

# After .env changes (also re-run "up -d": the file is passed in as env_file)
docker exec dev_cncnet_ladder_app php artisan optimize:clear

# Vite dev server; it also compiles SCSS
docker exec -it dev_cncnet_ladder_app npm run dev

# Queue and scheduler do not run in dev; start them by hand
docker exec -it dev_cncnet_ladder_app php artisan queue:listen --queue=findmatch,saveladderresult
docker exec dev_cncnet_ladder_app php artisan schedule:run
```

`scripts/import-db-backup.sh` downloads a production backup and **replaces** the local database with it (see `scripts/DATABASE_IMPORT_README.md`).

Dev URLs: site http://localhost:3000, phpMyAdmin http://localhost:8080, Vite http://localhost:5173, MariaDB on `localhost:3307`. Production: https://ladder.cncnet.org

### Pipeline commands
Used by the /feature agents. All commands run inside the container.
- Full tests: `docker exec dev_cncnet_ladder_app php artisan test`
- Filtered:   `docker exec dev_cncnet_ladder_app php artisan test --filter=<Name>`
- One file or folder: `docker exec dev_cncnet_ladder_app php artisan test tests/Unit/Services`
- Syntax:     `docker exec dev_cncnet_ladder_app php -l <file>`
- Lint/format/static analysis: none configured (no Pint, PHPStan or ESLint)
- Container up? `docker ps --filter name=dev_cncnet_ladder_app`
- PR base branch: `develop`

### Test database
Tests use the `testing` connection: a separate MariaDB database, `cncnet_api_testing`, on the same server. Nothing in the repo creates it, so a fresh environment needs it created by hand. With `RefreshDatabase`, it is built from `database/schema/testing-schema.sql` plus the migrations that dump doesn't list.

## Branches, Releases and Deployment

- Branch `feature/*` or `bugfix/*` from `develop` and open PRs against `develop`. A release is a `develop` → `main` PR (the `release-prep` skill writes it). `scripts/sync-develop-with-main.sh` merges `main` back afterwards; it pushes to `develop`.
- Every push to `main` deploys to production: `.github/workflows/build-and-deploy.yml` builds the app, queue and scheduler images, then pulls and recreates the containers on the server.
- The deploy does **not** run migrations. After a release that has any:
  ```bash
  docker exec cncnet_ladder_app_prod php artisan migrate --force
  ```
- Production containers are named `cncnet_ladder_<service>${ENV_SUFFIX}`, with `ENV_SUFFIX=_prod` on prod.
- Production env files: `.env` (compose variables), `.app.env` (Laravel), `.backup.env` (db-backup). In dev, Laravel reads `cncnet-api/.env`.

## Architecture

### Where code lives
- `app/Http/Services/`: most business logic (matchmaking, game results, points, players, replays).
- `app/Services/<Feature>/`: newer self-contained features (`Account`, `LadderEvents`, `MapPolls`, `MatchReports`, `UpsetAlerts`).
- `app/Actions/`: single-purpose operations, including the data assembly for the game and player detail pages.
- `app/Extensions/Qm/Matchup/`: matchmaking handlers.
- `bootstrap/app.php`: middleware aliases and the full schedule (there is no `Kernel.php`).

### Core data model
- A `Ladder` is one game/mode. Each month has its own `LadderHistory`; `$ladder->currentHistory()` is the current one. Games, points and caches belong to a history, not directly to a ladder.
- A `User` is an account; a `Player` is a nickname on one ladder. Duplicate accounts are linked through `users.primary_user_id`.
- A `Game` has many `GameReport`s (one per submitting player, plus generated ones). The one that counts has `best_report = true` and is referenced by `games.game_report_id`. Each report has a `PlayerGameReport` per player.
- `PlayerCache`/`ClanCache` hold the per-history standings the ladder pages read. They are updated as results arrive, so changing a game's best report means calling `LadderService::undoCache()` on the old report and `updateCache()` on the new one.
- **Points and ELO are different things.** Points are per month and computed from the ladder's `QmLadderRules` by `PointService` (for clans, via `ClanService`). ELO is in `user_ratings`; the `UserRating` model is read-only (`save()` throws), and users without a row are treated as 1200. `player_ratings` is the legacy table being phased out. The separate `elogen` container does the ELO computation on the cron in `docker/elogen/crontab`. The `update_player_ratings` command is a disabled stub, so tiers saved in `user_tiers` only change by hand in the admin panel (see `PlayerRatings.md`).

### Quick Match flow
1. The client polls `POST /api/v1/qm/{ladder}/{player}`, handled by `Api\V2\Qm\MatchUpController` (a v1 route with a V2 controller). `ApiQuickMatchController::matchRequest` is the old, unrouted version.
2. Middleware checks client version, pending account deletion, shadow ban, ban and verified email. Shadow-banned players get a normal "check back later" reply and never enter the queue.
3. The controller creates or updates the `QmQueueEntry` and dispatches `FindOpponentJob`, on each poll until a match is found.
4. The job picks a handler: `ClanMatchupHandler` if the ladder allows clans, `TeamMatchupHandler` if `player_count > 2`, otherwise `PlayerMatchupHandler`.
5. 1v1 filters opponents by tier, then by points difference, which widens with time in queue; 2v2 also applies the ladder's restricted ELO range to restricted players. `QmMapPickerService` then picks a map from the players' common maps. Observers never start a match; they are added to one that forms.
6. A `QmMatch` is created, and the next poll returns the spawn settings built by `QuickMatchSpawnService`.

### Game result flow
1. The client uploads a stats dump to `POST /api/v1/result/ladder/{ladderId}/game/{gameId}/player/{playerId}/pings/{sent}/{received}`, which queues `SaveLadderResultJob`.
2. The job calls `ApiLadderController::saveLadderResult()`, so the core of result processing is in that controller, not in a service.
3. The dump is parsed and saved by `GameService` (`DuneGameService` saves for `d2k`), then points are awarded by ladder type: `awardPlayerPoints`, `awardTeamPoints` or `awardClanPoints`.
4. `handleGameDispute()` decides which report is best:
   - Both reports disconnected, or both out of sync: a draw ("wash") report is created, and ping loss decides whether it, the new report or the existing one counts.
   - Otherwise a finished report beats an unfinished one, then a report more than 5 seconds longer wins unless it is out of sync.
   - In 2v2, `normalizeTeamWonFlags()` makes teammates' won flags agree.
5. Achievements are updated only for the ladder IDs hardcoded in `saveLadderResult()` (YR and Blitz).

### Queues
Production only runs workers for `findmatch` and `saveladderresult`. Nothing listens on `default`, so **every new job must call `$this->onQueue(...)`** with one of those; use `saveladderresult` for anything that isn't matchmaking.

### Other subsystems
- **Ladder events** (`app/Services/LadderEvents/`): community event dashboards. Award rules are in `config/ladder_events.php`; groups, manual winners and frozen results are in the database. `events:compute` stores the payload that the pages and API serve.
- **Replays** (`ReplayService`, `app/Http/Services/Replay/`, `config/replays.php`): uploaded to a private disk with a total size budget (oldest are evicted). Only YR replays can be parsed for stats, seals and chat, which also feeds the chat filter flags.
- **Map polls** (`app/Services/MapPolls/`): figures of closed polls are saved before the monthly QM prune deletes their source data.
- **Match reports** (`app/Services/MatchReports/`): saved to the database first, then sent to a Discord forum webhook by the scheduled `match-reports:deliver`.
- **Upset alerts** (`app/Services/UpsetAlerts/`): the scheduled `upset-alerts:deliver` posts `ra2-2v2` games whose winners each got 90+ points to a Discord webhook, and deletes the message if the result is overturned within 24 hours. It only reads results.
- **Account deletion** (`app/Services/Account/`, `AnonymizeUserAction`): accounts are anonymized after a grace period, not deleted. New features that store personal data need to be covered by `AnonymizeUserAction`.

### Permissions and caching
- Admin routes use the `restrict:<permission>` middleware (`canEditAnyLadders`, `adminRequired`, `isNewsAdmin`, `canAdminLadder`, `canModLadder`, `canTestLadder`). The ladder-specific ones need a `ladderId` or `ladderAbbreviation` route parameter. Users in the `God` group bypass all of them.
- Public cache middleware only sets `Cache-Control`: `cache.ultra.public` 15 s, `cache.short.public` 60 s, `cache.public` 5 min, `cache.long.public` 30 min.

## Code Patterns

### Querying a player's games
Join through `game_reports` and `games`, filter on `valid` and `best_report`, and prefix columns with their table (otherwise: "Column 'X' is ambiguous"):
```php
PlayerGameReport::where('player_game_reports.player_id', '=', $playerId)
    ->join('game_reports', 'game_reports.id', '=', 'player_game_reports.game_report_id')
    ->join('games', 'games.id', '=', 'game_reports.game_id')
    ->where('game_reports.valid', '=', true)
    ->where('game_reports.best_report', '=', true)
```

### Getting a game's map
`Game::map()` matches on `hash`, not a foreign key. Several maps can share a hash, so it may return the wrong one, and eager loading `map.mapHeaders.waypoints` through it can leave the relation loaded but null.

Prefer `$game->qmMap?->map ?? $game->map` (`games.qm_map_id` is only set on newer or backfilled games). If the result has no `mapHeaders`, look for another map with the same hash that does. `GetGameDetailAction::resolveMapWithHeaders()` is the reference implementation. Do this in the controller or action, not in views.
