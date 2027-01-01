<?php

namespace Tests\Feature\Account;

use App\Actions\User\AnonymizeUserAction;
use App\Actions\User\PlayerNameGenerator;
use App\Mail\AccountAnonymizedMail;
use App\Mail\AccountDeletionScheduledMail;
use App\Models\BanEvasionHash;
use App\Models\IpAddress;
use App\Models\MapPoll;
use App\Models\MapPollBallot;
use App\Services\MapPolls\MapPollResults;
use App\Services\MapPolls\MapPollService;
use Tests\Feature\MapPolls\HidesMapPollTables;
use App\Models\MatchReportThread;
use App\Models\MatchReportMessage;
use App\Models\MatchReport;
use App\Models\Game;
use App\Models\QmMap;
use App\Models\Player;
use App\Models\PlayerCache;
use App\Models\QmQueueEntry;
use App\Models\User;
use App\Models\UserSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AnonymizeUserActionTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;
    use HidesMapPollTables;

    private $ladder;
    private $history;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake();
        Cache::flush();
        config(['account_deletion.ban_hash_secret' => 'test-secret']);
        $this->ladder = $this->makeLadder(2);
        $this->history = $this->makeLadderHistory($this->ladder);
    }

    private function action(): AnonymizeUserAction
    {
        return app(AnonymizeUserAction::class);
    }

    private function tableCount(string $table, User $user): int
    {
        return DB::table($table)->where('user_id', $user->id)->count();
    }

    public function test_anonymizing_a_primary_also_anonymizes_duplicates_and_skips_already_anonymized_members(): void
    {
        [$primary, $d1, $d2] = $this->makeGroup('g', 2);
        DB::table('users')->where('id', $d2->id)->update(['anonymized_at' => '2026-01-01 00:00:00', 'name' => 'kept']);

        $result = $this->action()->execute($d1);

        $this->assertEqualsCanonicalizing([$primary->id, $d1->id], $result->userIds);
        $this->assertSame(2, $result->count());
        $this->assertNotNull($primary->fresh()->anonymized_at);
        $this->assertNotNull($d1->fresh()->anonymized_at);
        $this->assertSame('kept', $d2->fresh()->name);
        $this->assertSame('2026-01-01 00:00:00', $d2->fresh()->anonymized_at->format('Y-m-d H:i:s'));
    }

    public function test_user_row_is_scrubbed_and_structural_columns_are_kept(): void
    {
        [$primary, $dup] = $this->makeGroup('s', 1);
        $primary->alias = 'Bobby';
        $primary->discord_profile = 'disc';
        $primary->youtube_profile = 'yt';
        $primary->twitch_profile = 'tw';
        $primary->avatar_path = 'avatars/1/abc.png';
        $primary->remember_token = 'remember';
        $primary->group = 'Observer';
        $primary->save();
        $this->seedSideTables($primary);
        $oldHash = $primary->fresh()->password;
        $created = $primary->fresh()->created_at;

        $this->action()->execute($primary);

        $u = $primary->fresh();
        $d = $dup->fresh();
        $this->assertSame("Deleted User #{$u->id}", $u->name);
        $this->assertSame("Deleted User #{$u->id}", $u->alias);
        $this->assertSame("deleted+{$u->id}@invalid", $u->email);
        $this->assertFalse(Hash::check('sgp', $u->password));
        $this->assertNotSame($oldHash, $u->password);
        $this->assertNull($u->remember_token);
        $this->assertNull($u->discord_profile);
        $this->assertNull($u->youtube_profile);
        $this->assertNull($u->twitch_profile);
        $this->assertNull($u->avatar_path);
        $this->assertNull($u->ip_address_id);
        $this->assertNotNull($u->anonymized_at);
        $this->assertSame('Observer', $u->group);
        $this->assertSame($created->timestamp, $u->created_at->timestamp);
        $this->assertSame($primary->id, $d->primary_user_id);
    }

    public function test_players_get_distinct_deleted_names_and_player_caches_follow(): void
    {
        $user = $this->makeUser('bob');
        $second = $this->makeLadder(2);
        $p1 = $this->makePlayerWithGame($user, 'bob', $this->ladder, $this->history);
        $p2 = $this->makePlayerForLadder('bobyr', $second, $user);
        PlayerCache::forceCreate([
            'ladder_history_id' => $this->history->id, 'player_id' => $p2->id, 'player_name' => 'bobyr',
            'tier' => 1, 'points' => 1, 'wins' => 1, 'games' => 1, 'percentile' => 0, 'fps' => 0,
        ]);

        $this->action()->execute($user);

        $n1 = $p1->fresh()->username;
        $n2 = $p2->fresh()->username;
        $this->assertMatchesRegularExpression('/^Deleted-[0-9a-f]{8}$/', $n1);
        $this->assertMatchesRegularExpression('/^Deleted-[0-9a-f]{8}$/', $n2);
        $this->assertNotSame($n1, $n2);
        $this->assertSame([$n1], PlayerCache::where('player_id', $p1->id)->pluck('player_name')->all());
        $this->assertSame([$n2], PlayerCache::where('player_id', $p2->id)->pluck('player_name')->all());
    }

    public function test_a_colliding_generated_name_is_skipped(): void
    {
        $user = $this->makeUser('bob');
        $other = $this->makeUser('other');
        $this->makePlayerForLadder('Deleted-aaaaaaaa', $this->ladder, $other);
        $player = $this->makePlayerForLadder('bob', $this->ladder, $user);

        $this->app->bind(PlayerNameGenerator::class, fn () => new class extends PlayerNameGenerator {
            private array $queue = ['aaaaaaaa', 'bbbbbbbb'];
            protected function randomSuffix(): string
            {
                return array_shift($this->queue);
            }
        });

        $this->action()->execute($user);

        $this->assertSame('Deleted-bbbbbbbb', $player->fresh()->username);
    }

    public function test_personal_side_tables_are_cleared_and_history_is_kept(): void
    {
        $user = $this->makeUser('bob');
        $player = $this->makePlayerWithGame($user, 'bob', $this->ladder, $this->history);
        $this->seedSideTables($user);
        $this->makeActiveBan($user);
        DB::table('user_ratings')->insert(['user_id' => $user->id, 'rating' => 1500, 'created_at' => now(), 'updated_at' => now()]);
        $email = $user->email;
        $before = [
            'players' => $this->tableCount('players', $user),
            'pgr' => DB::table('player_game_reports')->where('player_id', $player->id)->count(),
            'ratings' => $this->tableCount('user_ratings', $user),
            'bans' => $this->tableCount('bans', $user),
        ];

        $this->action()->execute($user);

        foreach (['email_verifications', 'irc_associations', 'ip_address_histories', 'qm_user_ids'] as $table)
        {
            $this->assertSame(0, $this->tableCount($table, $user), $table);
        }
        $this->assertSame(0, DB::table('password_resets')->where('email', $email)->count());

        $this->assertSame(1, $this->settingsCount($user));
        $settings = UserSettings::where('user_id', $user->id)->first();
        $this->assertEquals(0, $settings->is_anonymous);
        $this->assertEquals(0, $settings->disabledPointFilter);
        $this->assertEquals(1, $settings->match_ai);

        $this->assertSame($before['players'], $this->tableCount('players', $user));
        $this->assertSame($before['pgr'], DB::table('player_game_reports')->where('player_id', $player->id)->count());
        $this->assertSame($before['ratings'], $this->tableCount('user_ratings', $user));
        $this->assertSame($before['bans'], $this->tableCount('bans', $user));
    }

    public function test_queue_entries_of_the_group_are_deleted_and_others_remain(): void
    {
        [$primary, $dup] = $this->makeGroup('q', 1);
        $other = $this->makeUser('stranger');
        $mine = $this->makePlayerForLadder('mine', $this->ladder, $dup);
        $theirs = $this->makePlayerForLadder('theirs', $this->ladder, $other);

        foreach ([$mine, $theirs] as $p)
        {
            $qmp = $this->makeQmMatchPlayer($p, $this->ladder);
            DB::table('qm_queue_entries')->insert([
                'qm_match_player_id' => $qmp->id, 'ladder_history_id' => $this->history->id,
                'rating' => 1, 'points' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->assertSame(2, QmQueueEntry::count());

        $this->action()->execute($primary);

        $this->assertSame(1, QmQueueEntry::count());
        $this->assertSame($theirs->id, QmQueueEntry::first()->qmPlayer->player_id);
    }

    public function test_avatar_file_is_deleted_after_commit(): void
    {
        $user = $this->makeUser('bob');
        Storage::put('avatars/1/abc.png', 'img');
        $user->avatar_path = 'avatars/1/abc.png';
        $user->save();

        $this->action()->execute($user);

        Storage::assertMissing('avatars/1/abc.png');
    }

    public function test_completion_mail_goes_once_to_each_original_address(): void
    {
        [$primary, $dup] = $this->makeGroup('m', 1);
        $pEmail = $primary->email;
        $dEmail = $dup->email;

        $this->action()->execute($primary);

        Mail::assertSent(AccountAnonymizedMail::class, 2);
        Mail::assertSent(AccountAnonymizedMail::class, fn ($m) => $m->hasTo($pEmail));
        Mail::assertSent(AccountAnonymizedMail::class, fn ($m) => $m->hasTo($dEmail));
        Mail::assertNotSent(AccountDeletionScheduledMail::class);
    }

    public function test_mailer_failure_keeps_the_anonymization_and_logs_only_the_user_id(): void
    {
        $user = $this->makeUser('bob');
        $email = $user->email;
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        Log::spy();

        $result = $this->action()->execute($user);

        $this->assertSame(1, $result->count());
        $this->assertNotNull($user->fresh()->anonymized_at);
        Log::shouldHaveReceived('error')->withArgs(
            fn ($message) => str_contains($message, '#' . $user->id) && !str_contains($message, $email) && !str_contains($message, 'bob')
        )->once();
    }

    public function test_a_failure_inside_the_transaction_rolls_everything_back(): void
    {
        [$primary, $dup] = $this->makeGroup('r', 1);
        Storage::put('avatars/1/keep.png', 'img');
        $primary->avatar_path = 'avatars/1/keep.png';
        $primary->save();
        $p1 = $this->makePlayerWithGame($primary, 'alpha', $this->ladder, $this->history);
        $p2 = $this->makePlayerWithGame($dup, 'bravo', $this->ladder, $this->history);
        $this->seedSideTables($primary);
        $this->seedSideTables($dup, ['9.9.9.9'], ['zzz']);
        $primaryBefore = $primary->fresh()->only(['name', 'email', 'password', 'anonymized_at']);

        $this->app->bind(PlayerNameGenerator::class, fn () => new class extends PlayerNameGenerator {
            private int $calls = 0;
            public function uniqueDeletedName(): string
            {
                if (++$this->calls > 1)
                {
                    throw new \RuntimeException('second rename fails');
                }
                return parent::uniqueDeletedName();
            }
        });

        try
        {
            $this->action()->execute($primary);
            $this->fail('Expected the exception to propagate');
        }
        catch (\RuntimeException $e)
        {
            $this->assertSame('second rename fails', $e->getMessage());
        }

        $this->assertEquals($primaryBefore, $primary->fresh()->only(['name', 'email', 'password', 'anonymized_at']));
        $this->assertNull($dup->fresh()->anonymized_at);
        $this->assertSame('alpha', $p1->fresh()->username);
        $this->assertSame('bravo', $p2->fresh()->username);
        $this->assertSame(['alpha'], PlayerCache::where('player_id', $p1->id)->pluck('player_name')->all());
        foreach ([$primary, $dup] as $u)
        {
            $this->assertSame(1, $this->tableCount('email_verifications', $u));
            $this->assertSame(2 - ($u->id === $dup->id ? 1 : 0), $this->tableCount('ip_address_histories', $u));
            $this->assertSame(1, $this->tableCount('qm_user_ids', $u));
            $this->assertEquals(1, UserSettings::where('user_id', $u->id)->first()->is_anonymous);
        }
        Mail::assertNothingSent();
        Storage::assertExists('avatars/1/keep.png');
    }

    /**
     * A QM match with one row for the player and one for an opponent, all connection columns set.
     */
    private function makeMatchWithConnectionData(Player $player, Player $opponent): array
    {
        $qmMatch = $this->makeQmMatch($this->ladder, QmMap::where('ladder_id', $this->ladder->id)->first());
        $ipId = IpAddress::getID('10.0.0.1');
        $connection = [
            'ip_address_id' => $ipId, 'ipv6_address_id' => $ipId, 'lan_address_id' => $ipId,
            'port' => 1234, 'ipv6_port' => 2345, 'lan_port' => 3456,
        ];
        $mine = $this->makeQmMatchPlayer($player, $this->ladder, $qmMatch, $connection + ['actual_side' => 2]);
        $theirs = $this->makeQmMatchPlayer($opponent, $this->ladder, $qmMatch, $connection);

        return [$qmMatch, $mine, $theirs];
    }

    private function connectionColumns(int $id): array
    {
        return (array) DB::table('qm_match_players')
            ->select('ip_address_id', 'ipv6_address_id', 'lan_address_id', 'port', 'ipv6_port', 'lan_port')
            ->where('id', $id)->first();
    }

    private function historyCounts(): array
    {
        return [
            DB::table('qm_matches')->count(), DB::table('games')->count(),
            DB::table('game_reports')->count(), DB::table('player_game_reports')->count(),
            DB::table('ip_addresses')->count(),
        ];
    }

    public function test_qm_connection_columns_are_nulled_for_the_group_players_only(): void
    {
        $user = $this->makeUser('bob');
        $player = $this->makePlayerWithGame($user, 'bobnick', $this->ladder, $this->history);
        $opponent = $this->makePlayerWithGame($this->makeUser('opp'), 'oppnick', $this->ladder, $this->history);
        [$qmMatch, $mine, $theirs] = $this->makeMatchWithConnectionData($player, $opponent);
        $mineBefore = DB::table('qm_match_players')->where('id', $mine->id)->first();
        $theirsBefore = $this->connectionColumns($theirs->id);
        $counts = $this->historyCounts();
        $points = PlayerCache::where('player_id', $player->id)->value('points');

        $this->action()->execute($user);

        $mineAfter = DB::table('qm_match_players')->where('id', $mine->id)->first();
        foreach (['id', 'qm_match_id', 'player_id', 'ladder_id', 'actual_side', 'tier'] as $column)
        {
            $this->assertEquals($mineBefore->$column, $mineAfter->$column);
        }
        $this->assertSame(array_fill_keys(array_keys($theirsBefore), null), $this->connectionColumns($mine->id));
        $this->assertEquals($theirsBefore, $this->connectionColumns($theirs->id));
        $this->assertSame($counts, $this->historyCounts());
        $this->assertEquals($points, PlayerCache::where('player_id', $player->id)->value('points'));
    }

    public function test_qm_connection_columns_keep_their_values_when_the_transaction_fails(): void
    {
        $user = $this->makeUser('bob');
        $player = $this->makePlayerForLadder('bobnick', $this->ladder, $user);
        $opponent = $this->makePlayerForLadder('oppnick', $this->ladder, $this->makeUser('opp'));
        [, $mine] = $this->makeMatchWithConnectionData($player, $opponent);
        $before = $this->connectionColumns($mine->id);

        $this->app->bind(PlayerNameGenerator::class, fn () => new class extends PlayerNameGenerator {
            public function uniqueDeletedName(): string
            {
                throw new \RuntimeException('rename fails');
            }
        });

        try
        {
            $this->action()->execute($user);
            $this->fail('Expected the exception to propagate');
        }
        catch (\RuntimeException $e)
        {
        }

        $this->assertEquals($before, $this->connectionColumns($mine->id));
    }

    public function test_qm_connection_stats_of_the_group_players_are_deleted_and_history_is_kept(): void
    {
        $user = $this->makeUser('bob');
        $player = $this->makePlayerWithGame($user, 'bobnick', $this->ladder, $this->history);
        $opponent = $this->makePlayerWithGame($this->makeUser('opp'), 'oppnick', $this->ladder, $this->history);
        [$qmMatch] = $this->makeMatchWithConnectionData($player, $opponent);
        $ipId = IpAddress::getID('10.0.0.2');
        $row = fn ($playerId, $peerId) => [
            'qm_match_id' => $qmMatch->id, 'player_id' => $playerId, 'peer_id' => $peerId,
            'ip_address_id' => $ipId, 'port' => 1234, 'rtt' => 50, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('qm_connection_stats')->insert([$row($player->id, 1), $row($player->id, 2), $row($opponent->id, 1)]);
        $opponentRow = (array) DB::table('qm_connection_stats')->where('player_id', $opponent->id)->first();
        $counts = $this->historyCounts();

        $this->action()->execute($user);

        $this->assertSame(0, DB::table('qm_connection_stats')->where('player_id', $player->id)->count());
        $this->assertEquals($opponentRow, (array) DB::table('qm_connection_stats')->where('player_id', $opponent->id)->first());
        $this->assertSame($counts, $this->historyCounts());
    }

    public function test_qm_connection_stats_are_kept_when_the_transaction_fails(): void
    {
        $user = $this->makeUser('bob');
        $player = $this->makePlayerForLadder('bobnick', $this->ladder, $user);
        $qmMatch = $this->makeQmMatch($this->ladder, QmMap::where('ladder_id', $this->ladder->id)->first());
        DB::table('qm_connection_stats')->insert([
            'qm_match_id' => $qmMatch->id, 'player_id' => $player->id, 'peer_id' => 1,
            'ip_address_id' => IpAddress::getID('10.0.0.3'), 'port' => 1, 'rtt' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->app->bind(PlayerNameGenerator::class, fn () => new class extends PlayerNameGenerator {
            public function uniqueDeletedName(): string
            {
                throw new \RuntimeException('rename fails');
            }
        });

        try
        {
            $this->action()->execute($user);
            $this->fail('Expected the exception to propagate');
        }
        catch (\RuntimeException $e)
        {
        }

        $this->assertSame(1, DB::table('qm_connection_stats')->where('player_id', $player->id)->count());
    }

    public function test_an_overlapping_run_that_finishes_first_leaves_one_email_and_one_set_of_ban_hashes(): void
    {
        $user = $this->makeUser('bob');
        $email = $user->email;
        $this->seedSideTables($user);
        $this->makeActiveBan($user);
        $player = $this->makePlayerForLadder('bobnick', $this->ladder, $user);
        $inner = null;
        $fired = false;
        $nameFromFirstRun = null;

        Event::listen(TransactionBeginning::class, function () use (&$fired, &$inner, &$nameFromFirstRun, $user, $player)
        {
            if ($fired)
            {
                return;
            }
            $fired = true;
            $inner = $this->action()->execute($user->fresh());
            $nameFromFirstRun = $player->fresh()->username;
        });

        $result = $this->action()->execute($user);

        $this->assertTrue($fired);
        $this->assertSame(1, $inner->count());
        $this->assertSame(0, $result->count());
        Mail::assertSent(AccountAnonymizedMail::class, 1);
        Mail::assertSent(AccountAnonymizedMail::class, fn ($mail) => $mail->hasTo($email));
        $rows = BanEvasionHash::where('source_user_id', $user->id)->get();
        $this->assertSame(1, $rows->where('type', 'email')->count());
        $this->assertSame(2, $rows->where('type', 'ip')->count());
        $this->assertSame(1, $rows->where('type', 'qm_user_id')->count());
        $this->assertMatchesRegularExpression('/^Deleted-[0-9a-f]{8}$/', $nameFromFirstRun);
        $this->assertSame($nameFromFirstRun, $player->fresh()->username);
    }

    public function test_the_group_is_read_with_a_locking_select_inside_the_transaction(): void
    {
        $user = $this->makeUser('bob');

        DB::enableQueryLog();
        $this->action()->execute($user);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertTrue($queries->contains(
            fn ($q) => str_starts_with($q, 'select') && str_contains($q, 'from `users`') && str_contains($q, 'primary_user_id') && str_ends_with(trim($q), 'for update')
        ));
    }

    public function test_running_twice_is_a_no_op_the_second_time(): void
    {
        $user = $this->makeUser('bob');
        $this->seedSideTables($user);
        $this->makeActiveBan($user);
        $player = $this->makePlayerForLadder('bobnick', $this->ladder, $user);
        $this->action()->execute($user);
        $snapshot = $user->fresh()->only(['name', 'email', 'password', 'anonymized_at']);
        $hashCount = BanEvasionHash::where('source_user_id', $user->id)->count();
        $playerName = $player->fresh()->username;
        Mail::fake();

        $result = $this->action()->execute($user->fresh());

        $this->assertSame($hashCount, BanEvasionHash::where('source_user_id', $user->id)->count());
        $this->assertSame($playerName, $player->fresh()->username);

        $this->assertSame(0, $result->count());
        $this->assertSame([], $result->userIds);
        $this->assertEquals($snapshot, $user->fresh()->only(['name', 'email', 'password', 'anonymized_at']));
        Mail::assertNothingSent();
    }

    public function test_active_ban_stores_only_hashes_of_email_ip_and_client_id(): void
    {
        $user = $this->makeUser('bob');
        $user->email = ' Bob@Example.com ';
        $user->save();
        $this->seedSideTables($user);
        $this->makeActiveBan($user);

        $this->action()->execute($user);

        $rows = BanEvasionHash::where('source_user_id', $user->id)->get();
        $this->assertSame(1, $rows->where('type', 'email')->count());
        $this->assertSame(2, $rows->where('type', 'ip')->count());
        $this->assertSame(1, $rows->where('type', 'qm_user_id')->count());
        $this->assertSame(hash_hmac('sha256', 'bob@example.com', 'test-secret'), $rows->firstWhere('type', 'email')->hash);
        $this->assertSame(hash_hmac('sha256', '1.2.3.4', 'test-secret'), $rows->where('type', 'ip')->first()->hash);
        foreach (['bob@example.com', '1.2.3.4', 'abc'] as $raw)
        {
            $this->assertSame(0, BanEvasionHash::where('hash', $raw)->count());
        }
    }

    public function test_expired_ban_stores_no_hashes(): void
    {
        $user = $this->makeUser('bob');
        $this->seedSideTables($user);
        $this->makeActiveBan($user, now()->subDay());

        $this->action()->execute($user);

        $this->assertSame(0, BanEvasionHash::count());
    }

    public function test_a_duplicates_active_ban_stores_hashes_for_the_whole_group(): void
    {
        [$primary, $dup] = $this->makeGroup('b', 1);
        $this->makeActiveBan($dup);

        $this->action()->execute($primary);

        $this->assertSame(1, BanEvasionHash::where('source_user_id', $primary->id)->where('type', 'email')->count());
        $this->assertSame(1, BanEvasionHash::where('source_user_id', $dup->id)->where('type', 'email')->count());
    }

    public function test_player_name_cache_for_each_ladder_is_forgotten(): void
    {
        $user = $this->makeUser('bob');
        $this->makePlayerForLadder('bob', $this->ladder, $user);
        $key = "getPlayerNames/{$this->ladder->id}";
        Cache::put($key, ['bob'], 600);

        $this->action()->execute($user);

        $this->assertFalse(Cache::has($key));
    }

    public function test_match_report_text_is_erased_across_linked_accounts_and_pending_messages_are_never_sent(): void
    {
        [$primary, $dup] = $this->makeGroup('r', 1);
        $other = $this->makeUser('other');
        $game = $this->makeReportableGame();

        $mine = $this->makeMatchReport($game, $primary);
        $theirs = $this->makeMatchReport($game, $other);
        $delivered = $this->makeMatchReportMessage($mine, ['posted_at' => now()]);
        $pending = $this->makeMatchReportMessage($mine);
        $linked = $this->makeMatchReportMessage($this->makeMatchReport($this->makeReportableGame(), $dup));
        $untouched = $this->makeMatchReportMessage($theirs);

        Http::fake();
        config(['services.discord_match_reports.webhook_url' => 'https://discord.test/api/webhooks/1/token']);

        $this->action()->execute($dup);
        Http::assertNothingSent();

        foreach ([$delivered, $pending, $linked] as $message)
        {
            $this->assertNull($message->fresh()->body);
        }
        $this->assertSame('delivered', $delivered->fresh()->status());
        $this->assertSame('failed', $pending->fresh()->status());
        $this->assertSame('failed', $linked->fresh()->status());
        $this->assertSame(3, MatchReport::count());
        $this->assertSame('words', $untouched->fresh()->body);
        $this->assertSame('pending', $untouched->fresh()->status());
    }

    private function makeReportableGame(): Game
    {
        $qmMap = QmMap::where('ladder_id', $this->ladder->id)->first();

        return Game::find($this->makeQmMatch($this->ladder, $qmMap)->game_id);
    }

    private function makeMatchReport(Game $game, User $user): MatchReport
    {
        MatchReportThread::firstOrCreate(['game_id' => $game->id]);

        return MatchReport::create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'primary_user_id' => $user->primaryId(),
            'tag' => 'others',
            'is_anonymous' => false,
        ]);
    }

    private function makeMatchReportMessage(MatchReport $report, array $state = []): MatchReportMessage
    {
        $message = MatchReportMessage::create([
            'match_report_thread_id' => MatchReportThread::where('game_id', $report->game_id)->value('id'),
            'match_report_id' => $report->id,
            'kind' => MatchReportMessage::KIND_REPORT,
            'body' => 'words',
        ]);
        $message->forceFill($state)->save();

        return $message;
    }

    /** Stores a ballot with one vote, held under the primary account given. */
    private function makeBallot(MapPoll $poll, User $savedBy, User $heldBy, string $comment): MapPollBallot
    {
        $ballot = MapPollBallot::create([
            'map_poll_id' => $poll->id,
            'user_id' => $savedBy->id,
            'primary_user_id' => $heldBy->id,
            'comment' => $comment,
        ]);
        $ballot->votes()->create(['map_poll_map_id' => $poll->maps()->first()->id, 'is_like' => true]);

        return $ballot;
    }

    private function makeMapPoll(): MapPoll
    {
        return app(MapPollService::class)->open($this->ladder, 'Map feedback', now()->addWeek());
    }

    public function test_map_poll_comments_of_the_whole_group_are_erased_and_votes_are_kept(): void
    {
        [$primary, $dup] = $this->makeGroup('p', 1);
        $other = $this->makeUser('other');
        $poll = $this->makeMapPoll();
        $mine = $this->makeBallot($poll, $dup, $primary, 'my comment');
        $theirs = $this->makeBallot($poll, $other, $other, 'their comment');
        $savedAt = $mine->updated_at->toDateTimeString();
        $this->travel(1)->hours();

        $this->action()->execute($primary);

        $this->assertNull(DB::table('map_poll_ballots')->where('id', $mine->id)->value('comment'));
        $this->assertSame($savedAt, $mine->fresh()->updated_at->toDateTimeString());
        $this->assertSame('their comment', $theirs->fresh()->comment);
        $this->assertSame(['their comment'], app(MapPollResults::class)->comments($poll)->all());
        $this->assertSame(2, app(MapPollResults::class)->rows($poll, 'likes', 'desc')->first()['likes']);
    }

    public function test_a_map_poll_comment_held_under_an_already_erased_account_is_erased(): void
    {
        [$primary, $dup] = $this->makeGroup('h', 1);
        DB::table('users')->where('id', $primary->id)->update(['anonymized_at' => '2026-01-01 00:00:00']);
        $ballot = $this->makeBallot($this->makeMapPoll(), $primary, $primary, 'old comment');

        $this->action()->execute($dup->fresh());

        $this->assertNull($ballot->fresh()->comment);
    }

    public function test_erasure_works_before_the_map_poll_tables_exist(): void
    {
        $user = $this->makeUser('early');

        $this->withoutPollTables(function () use ($user)
        {
            $this->action()->execute($user);

            $this->assertNotNull($user->fresh()->anonymized_at);
        });
    }
}
