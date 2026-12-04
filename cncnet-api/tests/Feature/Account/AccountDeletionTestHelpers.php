<?php

namespace Tests\Feature\Account;

use App\Models\Ban;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\Player;
use App\Models\PlayerCache;
use App\Models\User;
use App\Models\UserSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Api\Player\PlayedGameHelper;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;

/**
 * Fixtures shared by the account deletion / anonymization tests.
 * Builds on the QM helpers (makeUser, makeLadder, ...).
 */
trait AccountDeletionTestHelpers
{
    use QmPlayerHelper;
    use PlayedGameHelper;

    /**
     * Primary user plus $duplicates duplicate users linked through primary_user_id.
     *
     * @return User[] [primary, duplicate1, ...]
     */
    protected function makeGroup(string $base = 'grp', int $duplicates = 1): array
    {
        $primary = $this->makeUser($base . 'p');
        $group = [$primary];
        for ($i = 1; $i <= $duplicates; $i++)
        {
            $dup = $this->makeUser($base . 'd' . $i);
            $dup->primary_user_id = $primary->id;
            $dup->save();
            $group[] = $dup->fresh();
        }

        return $group;
    }

    /**
     * Creates a player for the user on the ladder with a played game and a player_caches row.
     */
    protected function makePlayerWithGame(User $user, string $username, Ladder $ladder, ?LadderHistory $history = null): Player
    {
        $player = $this->makePlayerForLadder($username, $ladder, $user);
        $this->makePlayedGame($player, $ladder);
        $history = $history ?? LadderHistory::where('ladder_id', $ladder->id)->first();

        $pgr = DB::table('player_game_reports')->where('player_id', $player->id)->first();
        DB::table('games')->where('id', $pgr->game_id)->update([
            'ladder_history_id' => $history->id,
            'game_report_id' => $pgr->game_report_id,
        ]);

        PlayerCache::forceCreate([
            'ladder_history_id' => $history->id,
            'player_id' => $player->id,
            'player_name' => $player->username,
            'tier' => 1,
            'points' => 120, 'wins' => 5, 'games' => 9, 'percentile' => 0, 'fps' => 30,
        ]);

        return $player;
    }

    /**
     * Personal rows in every table the anonymization deletes by user.
     * Returns the ip addresses and QM client ids that were created.
     */
    protected function seedSideTables(User $user, array $ips = ['1.2.3.4', '5.6.7.8'], array $qmIds = ['abc']): array
    {
        DB::table('email_verifications')->insert([
            'user_id' => $user->id, 'token' => 'tok' . $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('irc_associations')->insert([
            'irc_hostmask_id' => 1, 'user_id' => $user->id, 'ladder_id' => 1, 'player_id' => 1, 'clan_id' => 0,
            'created_at' => now(), 'updated_at' => now(), 'refreshed_at' => now(),
        ]);
        DB::table('password_resets')->insert([
            'email' => $user->email, 'token' => 'reset', 'created_at' => now(),
        ]);

        foreach ($ips as $i => $address)
        {
            $ipId = DB::table('ip_addresses')->insertGetId([
                'address' => $address, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ip_address_histories')->insert([
                'user_id' => $user->id, 'ip_address_id' => $ipId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($i === 0)
            {
                DB::table('users')->where('id', $user->id)->update(['ip_address_id' => $ipId]);
            }
        }
        foreach ($qmIds as $qmId)
        {
            DB::table('qm_user_ids')->insert([
                'qm_user_id' => $qmId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('user_settings')->where('user_id', $user->id)->delete();
        DB::table('user_settings')->insert([
            'user_id' => $user->id, 'is_anonymous' => 1, 'disabledPointFilter' => 1, 'match_ai' => 0,
        ]);

        return ['ips' => $ips, 'qm_ids' => $qmIds];
    }

    protected function makeActiveBan(User $user, $expires = null): Ban
    {
        return Ban::create([
            'admin_id' => $user->id,
            'user_id' => $user->id,
            'ban_type' => 0,
            'internal_note' => 'note',
            'plubic_reason' => 'reason',
            'expires' => $expires ?? now()->addDay(),
        ]);
    }

    protected function settingsCount(User $user): int
    {
        return UserSettings::where('user_id', $user->id)->count();
    }
}
