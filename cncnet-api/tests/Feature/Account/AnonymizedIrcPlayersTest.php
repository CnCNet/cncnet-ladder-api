<?php

namespace Tests\Feature\Account;

use App\Actions\User\AnonymizeUserAction;
use App\Actions\User\PlayerNameGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AnonymizedIrcPlayersTest extends TestCase
{
    use RefreshDatabase;
    use AccountDeletionTestHelpers;

    private $ladder;
    private $user;
    private $player;
    private $other;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();

        $this->ladder = $this->makeLadder(2);
        $this->user = $this->makeUser('bobby');
        $this->player = $this->makePlayerForLadder('bobnick', $this->ladder, $this->user);
        $this->other = $this->makePlayerForLadder('carol', $this->ladder, $this->makeUser('carolu'));

        foreach ([$this->player, $this->other] as $p)
        {
            DB::table('irc_players')->insert([
                'player_id' => $p->id, 'ladder_id' => $this->ladder->id, 'username' => $p->username,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_the_irc_player_list_no_longer_returns_the_old_nickname_after_anonymization(): void
    {
        $this->getJson('/api/v1/irc/tl/players')->assertOk()->assertSee('bobnick');

        app(AnonymizeUserAction::class)->execute($this->user);

        $newName = $this->player->fresh()->username;
        $response = $this->getJson('/api/v1/irc/tl/players')->assertOk();
        $this->assertStringNotContainsString('bobnick', $response->getContent());
        $this->assertContains(['id' => $this->player->id, 'username' => $newName], $response->json());
        $this->assertContains(['id' => $this->other->id, 'username' => 'carol'], $response->json());
    }

    public function test_the_ladder_player_list_no_longer_returns_the_old_nickname_after_anonymization(): void
    {
        $this->getJson('/api/v1/ladder/tl/players')->assertOk()->assertSee('bobnick');

        app(AnonymizeUserAction::class)->execute($this->user);

        $this->assertStringNotContainsString('bobnick', $this->getJson('/api/v1/ladder/tl/players')->assertOk()->getContent());
    }

    public function test_irc_player_usernames_are_unchanged_when_the_transaction_fails(): void
    {
        [$primary, $dup] = $this->makeGroup('r', 1);
        $p1 = $this->makePlayerForLadder('alpha', $this->ladder, $primary);
        $p2 = $this->makePlayerForLadder('bravo', $this->ladder, $dup);
        foreach ([$p1, $p2] as $p)
        {
            DB::table('irc_players')->insert([
                'player_id' => $p->id, 'ladder_id' => $this->ladder->id, 'username' => $p->username,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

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
            app(AnonymizeUserAction::class)->execute($primary);
            $this->fail('Expected the exception to propagate');
        }
        catch (\RuntimeException $e)
        {
            $this->assertSame('second rename fails', $e->getMessage());
        }

        $this->assertSame('alpha', DB::table('irc_players')->where('player_id', $p1->id)->value('username'));
        $this->assertSame('bravo', DB::table('irc_players')->where('player_id', $p2->id)->value('username'));
    }
}
