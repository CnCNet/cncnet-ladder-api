<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Account\AccountTestHelpers;
use Tests\TestCase;

/**
 * POST /admin/users/edit/{userId} with removeUserAvatar: clears the path and deletes the file.
 */
class AdminRemoveUserAvatarTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->withoutVite();
    }

    // #596
    public function test_admin_remove_avatar_deletes_the_file_and_clears_the_path(): void
    {
        $admin = $this->makeUser('AvatarAdmin', User::God);
        $user = $this->makeUser('AvatarTarget');
        $this->makeSettings($user); // updateUser writes to userSettings
        Storage::put("avatars/{$user->id}/a.png", 'x');
        $user->avatar_path = "avatars/{$user->id}/a.png";
        $user->save();

        $this->actingAs($admin)
            ->post("/admin/users/edit/{$user->id}", ['userId' => $user->id, 'removeUserAvatar' => 'on'])
            ->assertOk();

        $this->assertNull($user->fresh()->avatar_path);
        Storage::assertMissing("avatars/{$user->id}/a.png");
    }
}
