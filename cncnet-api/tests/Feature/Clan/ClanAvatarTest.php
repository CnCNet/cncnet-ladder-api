<?php

namespace Tests\Feature\Clan;

use App\Models\Clan;
use App\Models\Ladder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

/**
 * POST /clans/{ladder}/edit/{clanId}/avatar: stores, replaces and removes the clan avatar file.
 */
class ClanAvatarTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private Clan $clan;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();

        $ladder = Ladder::factory()->create(['abbreviation' => 'tl']);
        $this->clan = Clan::factory()->create(['ladder_id' => $ladder->id]);
        $this->user = $this->makeUser('ClanOwner');
    }

    private function save(array $data)
    {
        // The edit form posts the clan id as a hidden "id" field, and the controller reads it from there.
        return $this->actingAs($this->user)
            ->post("/clans/tl/edit/{$this->clan->id}/avatar", ['id' => $this->clan->id] + $data);
    }

    // #596
    public function test_png_avatar_is_stored_under_the_clan_directory(): void
    {
        $this->save(['avatar' => UploadedFile::fake()->image('a.png', 600, 600)])
            ->assertSessionHas('success', 'Successfully updated Clan Avatar.');

        $path = $this->clan->fresh()->avatar_path;
        $this->assertMatchesRegularExpression('#^avatars/clans/' . $this->clan->id . '/[0-9a-f]{32}\.png$#', $path);
        Storage::assertExists($path);
    }

    // #596: the old GIF branch used copy() to a relative path outside the disk
    public function test_gif_avatar_is_stored_through_storage_unchanged(): void
    {
        $gif = UploadedFile::fake()->image('anim.gif', 64, 64);
        $contents = file_get_contents($gif->getRealPath());

        $this->save(['avatar' => $gif])->assertSessionHasNoErrors();

        $expected = 'avatars/clans/' . $this->clan->id . '/' . md5($contents) . '.gif';
        $this->assertSame($expected, $this->clan->fresh()->avatar_path);
        $this->assertSame($contents, Storage::get($expected));
    }

    // #596
    public function test_replacing_avatar_deletes_the_old_file(): void
    {
        $this->save(['avatar' => UploadedFile::fake()->image('a.png', 400, 400)]);
        $first = $this->clan->fresh()->avatar_path;

        $this->save(['avatar' => UploadedFile::fake()->image('b.gif', 64, 64)]);
        $second = $this->clan->fresh()->avatar_path;

        $this->assertNotSame($first, $second);
        Storage::assertExists($second);
        Storage::assertMissing($first);
    }

    // #596
    public function test_remove_avatar_deletes_the_file_and_clears_the_path(): void
    {
        $this->save(['avatar' => UploadedFile::fake()->image('a.png', 400, 400)]);
        $path = $this->clan->fresh()->avatar_path;

        $this->save(['removeAvatar' => '1'])->assertSessionHas('success');

        $this->assertNull($this->clan->fresh()->avatar_path);
        Storage::assertMissing($path);
    }

    // #596: an unchecked box must not remove
    public function test_remove_avatar_zero_does_not_remove(): void
    {
        $this->save(['avatar' => UploadedFile::fake()->image('a.png', 400, 400)]);
        $path = $this->clan->fresh()->avatar_path;

        $this->save(['removeAvatar' => '0']);

        $this->assertSame($path, $this->clan->fresh()->avatar_path);
        Storage::assertExists($path);
    }

    // #596
    public function test_avatar_over_limit_is_rejected_and_keeps_the_current_one(): void
    {
        $this->save(['avatar' => UploadedFile::fake()->image('a.png', 400, 400)]);
        $path = $this->clan->fresh()->avatar_path;

        $this->save(['avatar' => UploadedFile::fake()->image('big.png', 300, 300)->size(2001)])
            ->assertSessionHasErrors('avatar');

        $this->assertSame($path, $this->clan->fresh()->avatar_path);
        Storage::assertExists($path);
    }
}
