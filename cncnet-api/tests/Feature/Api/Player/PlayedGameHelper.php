<?php

namespace Tests\Feature\Api\Player;

use App\Models\Game;
use App\Models\QmMap;
use Illuminate\Support\Facades\DB;

trait PlayedGameHelper
{
    /**
     * Gives the player one game report on a game created this month.
     */
    protected function makePlayedGame($player, $ladder): void
    {
        $this->makeLadderHistory($ladder);
        $qmMap = QmMap::where('ladder_id', $ladder->id)->first();
        $qmMatch = $this->makeQmMatch($ladder, $qmMap);
        $game = Game::find($qmMatch->game_id);

        $reportId = DB::table('game_reports')->insertGetId([
            'game_id' => $game->id,
            'player_id' => $player->id,
            'best_report' => 1,
            'manual_report' => 0,
            'duration' => 100,
            'valid' => 1,
            'finished' => 1,
            'fps' => 30,
            'oos' => 0,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('player_game_reports')->insert([
            'game_id' => $game->id,
            'game_report_id' => $reportId,
            'player_id' => $player->id,
            'local_id' => 0,
            'local_team_id' => 0,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
