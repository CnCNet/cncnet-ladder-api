<?php

namespace Tests\Feature\MapPolls;

use App\Models\Ban;
use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\LadderHistory;
use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Models\MapPollMap;
use App\Models\MapSideString;
use App\Models\Player;
use App\Models\QmMap;
use App\Models\QmMatch;
use App\Models\User;
use App\Services\MapPolls\MapPollService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;

trait MapPollTestHelpers
{
    use QmPlayerHelper;

    private Ladder $ladder;

    private int $userCount = 0;

    /** A ladder whose pool has four valid maps. */
    private function setUpLadder(): void
    {
        Cache::flush();
        $this->ladder = $this->makePollLadder('tl', 'Test ladder');
    }

    private function makePollLadder(string $abbreviation, string $name): Ladder
    {
        $ladder = $this->makeLadder(2);
        DB::table('ladders')->where('id', $ladder->id)->update(['abbreviation' => $abbreviation, 'name' => $name]);

        return $ladder->fresh();
    }

    private function poolMaps(?Ladder $ladder = null): Collection
    {
        $ladder ??= $this->ladder;

        return QmMap::where('map_pool_id', $ladder->fresh()->map_pool_id)->orderBy('bit_idx')->get();
    }

    private function historyFor(Ladder $ladder, int $monthsAgo = 0): LadderHistory
    {
        $start = now()->startOfMonth()->subMonthsNoOverflow($monthsAgo);

        return LadderHistory::where('ladder_id', $ladder->id)->where('starts', $start)->first()
            ?? LadderHistory::factory()->create([
                'ladder_id' => $ladder->id,
                'starts' => $start,
                'ends' => $start->copy()->endOfMonth(),
                'short' => $start->format('n-Y'),
            ]);
    }

    /** A verified user with this many counted games on the ladder this month. */
    private function makeVoter(string $name, int $games = 5, ?Ladder $ladder = null): User
    {
        $user = $this->makeUser($name);
        $this->addGames($user, $games, $ladder);

        return $user;
    }

    private function playerFor(User $user, ?Ladder $ladder = null): Player
    {
        $ladder ??= $this->ladder;

        return Player::where('user_id', $user->id)->where('ladder_id', $ladder->id)->first()
            ?? $this->makePlayerForLadder($user->name . '_' . $ladder->id, $ladder, $user);
    }

    /** @return int[] game ids */
    private function addGames(
        User $user,
        int $count,
        ?Ladder $ladder = null,
        int $monthsAgo = 0,
        bool $spectator = false,
        bool $best = true,
        bool $valid = true,
    ): array {
        $ladder ??= $this->ladder;
        $player = $this->playerFor($user, $ladder);
        $history = $this->historyFor($ladder, $monthsAgo);
        $ids = [];

        for ($i = 0; $i < $count; $i++)
        {
            $gameId = $this->insertGame($history->id);
            $reportId = $this->insertReport($gameId, $player->id, $best, $valid);
            $this->insertPlayerReport($gameId, $reportId, $player->id, $spectator);
            $ids[] = $gameId;
        }

        return $ids;
    }

    private function insertGame(int $historyId, array $attributes = []): int
    {
        return DB::table('games')->insertGetId(array_merge([
            'ladder_history_id' => $historyId,
            'wol_game_id' => 0,
            'crat' => 0,
            'cred' => 0,
            'shrt' => 0,
            'supr' => 0,
            'unit' => 0,
            'plrs' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    private function insertReport(int $gameId, int $playerId, bool $best = true, bool $valid = true): int
    {
        $reportId = DB::table('game_reports')->insertGetId([
            'game_id' => $gameId,
            'player_id' => $playerId,
            'best_report' => $best,
            'manual_report' => 0,
            'duration' => 100,
            'valid' => $valid,
            'finished' => 1,
            'fps' => 60,
            'oos' => 0,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('games')->where('id', $gameId)->update(['game_report_id' => $reportId]);

        return $reportId;
    }

    private function insertPlayerReport(int $gameId, int $reportId, int $playerId, bool $spectator = false): void
    {
        DB::table('player_game_reports')->insert([
            'game_id' => $gameId,
            'game_report_id' => $reportId,
            'player_id' => $playerId,
            'local_id' => 0,
            'local_team_id' => 0,
            'points' => 0,
            'stats_id' => 0,
            'disconnected' => 0,
            'no_completion' => 0,
            'quit' => 0,
            'won' => 0,
            'draw' => 0,
            'defeated' => 0,
            'spectator' => $spectator,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function link(User $primary, User $duplicate): void
    {
        DB::table('users')->whereIn('id', [$primary->id, $duplicate->id])->update(['primary_user_id' => $primary->id]);
        $primary->refresh();
        $duplicate->refresh();
    }

    private function unlink(User ...$users): void
    {
        foreach ($users as $user)
        {
            DB::table('users')->where('id', $user->id)->update(['primary_user_id' => null]);
            $user->refresh();
        }
    }

    private function ban(User $user, $expires, int $type = 1): Ban
    {
        return Ban::create([
            'admin_id' => $user->id,
            'user_id' => $user->id,
            'ban_type' => $type,
            'internal_note' => 'note',
            'plubic_reason' => 'reason',
            'expires' => $expires,
        ]);
    }

    private function makeStaff(string $name, array $flags, ?Ladder $ladder = null): User
    {
        $user = $this->makeUser($name);
        $admin = LadderAdmin::findOrCreate($user->id, ($ladder ?? $this->ladder)->id);
        $admin->admin = $flags['admin'] ?? false;
        $admin->moderator = $flags['moderator'] ?? false;
        $admin->tester = $flags['tester'] ?? false;
        $admin->save();

        return $user;
    }

    private function makeMod(string $name, ?Ladder $ladder = null): User
    {
        return $this->makeStaff($name, ['moderator' => true], $ladder);
    }

    private function makeAdmin(string $name, ?Ladder $ladder = null): User
    {
        return $this->makeStaff($name, ['admin' => true, 'moderator' => true], $ladder);
    }

    private function openPoll(?Ladder $ladder = null, string $title = 'Map feedback', ?Carbon $closesAt = null): MapPoll
    {
        return app(MapPollService::class)->open($ladder ?? $this->ladder, $title, $closesAt ?? now()->addWeek());
    }

    /** The poll's map ids, in pool order. */
    private function mapIds(MapPoll $poll): array
    {
        return $poll->maps()->pluck('id')->all();
    }

    private function mapByPosition(MapPoll $poll, int $position): MapPollMap
    {
        return $poll->maps()->get()[$position];
    }

    /** Stores a ballot directly, bypassing the voting rules. */
    private function storeBallot(MapPoll $poll, User $user, array $likes = [], array $dislikes = [], ?string $comment = null): MapPollBallot
    {
        $ballot = MapPollBallot::create([
            'map_poll_id' => $poll->id,
            'user_id' => $user->id,
            'primary_user_id' => $user->primaryId(),
            'comment' => $comment,
        ]);

        foreach ([[$likes, true], [$dislikes, false]] as [$ids, $isLike])
        {
            foreach ($ids as $id)
            {
                $ballot->votes()->create(['map_poll_map_id' => $id, 'is_like' => $isLike]);
            }
        }

        return $ballot;
    }

    /**
     * A Quick Match on the map, with one match entry for each list of vetoed positions.
     * A null list is an entry that recorded no map choices.
     */
    private function makeMatchWithVetoes(QmMap $qmMap, array $entries, array $observers = []): QmMatch
    {
        $ladder = Ladder::find($qmMap->ladder_id);
        $this->historyFor($ladder);
        $match = $this->makeQmMatch($ladder, $qmMap);
        DB::table('games')->where('id', $match->game_id)->update(['qm_map_id' => $qmMap->id]);
        $positions = QmMap::where('map_pool_id', $qmMap->map_pool_id)->max('bit_idx');

        foreach ([[$entries, false], [$observers, true]] as [$lists, $isObserver])
        {
            foreach ($lists as $vetoed)
            {
                $value = $vetoed === null ? null : implode(',', array_map(
                    fn ($position) => in_array($position, $vetoed, true) ? MapSideString::VETOED : 0,
                    range(0, $positions)
                ));
                $this->insertMatchEntry($match, $value, $isObserver);
            }
        }

        return $match;
    }

    private function insertMatchEntry(QmMatch $match, ?string $mapSides, bool $isObserver = false): void
    {
        DB::table('qm_match_players')->insert([
            'waiting' => 0,
            'player_id' => 0,
            'ladder_id' => $match->ladder_id,
            'map_bitfield' => 0,
            'chosen_side' => 0,
            'actual_side' => 0,
            'qm_match_id' => $match->id,
            'map_sides_id' => MapSideString::findValue($mapSides)?->id,
            'tier' => 1,
            'is_observer' => $isObserver,
            'created_at' => $match->created_at,
            'updated_at' => $match->created_at,
        ]);
    }

    /**
     * Runs the callback as if the poll migration had not been run. Renaming commits the test's
     * transaction, so the next test starts from a fresh database.
     */
    private function withoutPollTables(Closure $callback): void
    {
        $tables = ['map_poll_votes', 'map_poll_ballots', 'map_poll_maps', 'map_polls'];
        RefreshDatabaseState::$migrated = false;
        Schema::disableForeignKeyConstraints();

        try
        {
            foreach ($tables as $table)
            {
                Schema::rename($table, "hidden_{$table}");
            }

            $callback();
        }
        finally
        {
            foreach ($tables as $table)
            {
                if (Schema::hasTable("hidden_{$table}"))
                {
                    Schema::rename("hidden_{$table}", $table);
                }
            }
            Schema::enableForeignKeyConstraints();
        }
    }
}
