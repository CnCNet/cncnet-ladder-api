<?php

namespace Tests\Feature\UpsetAlerts;

use App\Models\Game;
use App\Models\Ladder;
use App\Models\Player;
use App\Models\QmMap;
use App\Models\UpsetAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;

trait UpsetAlertTestHelpers
{
    use QmPlayerHelper;

    private const WEBHOOK_TOKEN = 'upset-token-xyz';
    private const WEBHOOK_URL = 'https://discord.test/api/webhooks/2/upset-token-xyz';

    private Ladder $ladder;
    private $history;

    /** @var array<string, Player> */
    private array $players = [];

    /** A ra2-2v2 ladder with no webhook configured. */
    private function setUpUpsetLadder(): void
    {
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.discord_upsets' => ['webhook_url' => null]]);

        $this->ladder = $this->makeUpsetLadder('ra2-2v2');
        $this->history = $this->makeLadderHistory($this->ladder);
    }

    private function makeUpsetLadder(string $abbreviation): Ladder
    {
        $ladder = $this->makeLadder(4, true);
        $ladder->update(['abbreviation' => $abbreviation]);

        return $ladder->fresh();
    }

    private function configureWebhook(): void
    {
        config(['services.discord_upsets' => ['webhook_url' => self::WEBHOOK_URL]]);
    }

    private function player(string $name, Ladder $ladder): Player
    {
        return $this->players["{$ladder->id}:{$name}"]
            ??= $this->makePlayerForLadder($name, $ladder, $this->makeUser("{$name}-{$ladder->id}-" . count($this->players)));
    }

    /**
     * A played 2v2 game. The first two names are one team and win by default.
     *
     * Options: names, points, won, draw, teams, observers, ladder, history, age (seconds since the first report).
     */
    private function makeUpsetGame(array $options = []): Game
    {
        $ladder = $options['ladder'] ?? $this->ladder;
        $history = $options['history'] ?? $this->history;
        $age = $options['age'] ?? 300;
        $created = now()->subSeconds($age);

        $qmMap = QmMap::where('ladder_id', $ladder->id)->first();
        $game = Game::find($this->makeQmMatch($ladder, $qmMap)->game_id);
        $game->ladder_history_id = $history->id;
        $game->qm_map_id = $qmMap->id;
        $game->created_at = $created;
        $game->save();

        $this->addReport($game, $options + ['age' => $age]);

        return $game->fresh();
    }

    /** Adds a report to the game, by default as the counting one. */
    private function addReport(Game $game, array $options = []): int
    {
        $ladder = $options['ladder'] ?? $this->ladder;
        $names = $options['names'] ?? ['alice', 'bob', 'carol', 'dave'];
        $points = $options['points'] ?? [92, 92, -78, -78];
        $won = $options['won'] ?? [true, true, false, false];
        $draw = $options['draw'] ?? false;
        $teams = $options['teams'] ?? [0, 0, 1, 1];
        $best = $options['best'] ?? true;
        $at = now()->subSeconds($options['age'] ?? 0);

        $reportId = DB::table('game_reports')->insertGetId([
            'game_id' => $game->id,
            'player_id' => $this->player($names[0] ?? 'alice', $ladder)->id,
            'best_report' => $best ? 1 : 0,
            'manual_report' => 0,
            'duration' => 332,
            'valid' => 1,
            'finished' => 1,
            'fps' => 60,
            'oos' => 0,
            'clan_id' => 0,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        $rows = [];
        foreach ($names as $i => $name)
        {
            $rows[] = [$name, $points[$i], $won[$i], $teams[$i], false];
        }
        foreach ($options['observers'] ?? [] as $name)
        {
            $rows[] = [$name, 0, false, -1, true];
        }

        foreach ($rows as $i => [$name, $playerPoints, $playerWon, $team, $spectator])
        {
            DB::table('player_game_reports')->insert([
                'game_id' => $game->id,
                'game_report_id' => $reportId,
                'player_id' => $this->player($name, $ladder)->id,
                'local_id' => $i,
                'local_team_id' => $team,
                'points' => $playerPoints,
                'stats_id' => 0,
                'won' => $playerWon ? 1 : 0,
                'draw' => $draw ? 1 : 0,
                'spectator' => $spectator ? 1 : 0,
                'clan_id' => 0,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }

        if ($best)
        {
            DB::table('game_reports')->where('game_id', $game->id)->where('id', '!=', $reportId)->update(['best_report' => 0]);
            DB::table('games')->where('id', $game->id)->update(['game_report_id' => $reportId]);
        }

        return $reportId;
    }

    private function alertFor(Game $game): ?UpsetAlert
    {
        return UpsetAlert::where('game_id', $game->id)->first();
    }
}
