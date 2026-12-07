<?php

namespace Tests\Unit\Services;

use App\Http\Services\AvatarService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AvatarServiceTest extends TestCase
{
    private AvatarService $avatarService;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->avatarService = new AvatarService();
    }

    public function test_gif_is_detected_by_content_not_by_file_name(): void
    {
        // A real temp file: fake() uploads guess the MIME type from the name, not the content.
        $tmp = tempnam(sys_get_temp_dir(), 'avatar');
        $source = UploadedFile::fake()->image('anim.gif', 64, 64);
        copy($source->getRealPath(), $tmp);
        $disguised = new UploadedFile($tmp, 'anim.png', null, null, true);

        $path = $this->avatarService->store($disguised, 'avatars/1');
        @unlink($tmp);

        $this->assertStringEndsWith('.gif', $path);
        Storage::assertExists($path);
    }

    public function test_non_gif_is_resized_to_a_300_png(): void
    {
        $path = $this->avatarService->store(UploadedFile::fake()->image('a.jpg', 800, 600), 'avatars/1');

        $this->assertStringEndsWith('.png', $path);
        [$width, $height] = getimagesizefromstring(Storage::get($path));
        $this->assertSame([300, 300], [$width, $height]);
    }

    public function test_delete_removes_a_file_under_the_avatar_root(): void
    {
        Storage::put('avatars/1/a.png', 'x');

        $this->avatarService->delete('avatars/1/a.png');

        Storage::assertMissing('avatars/1/a.png');
    }

    public function test_delete_ignores_paths_outside_the_avatar_root(): void
    {
        Storage::put('replays/keep.rpl', 'x');

        $this->avatarService->delete('replays/keep.rpl');
        $this->avatarService->delete('avatars/../replays/keep.rpl');

        Storage::assertExists('replays/keep.rpl');
    }

    public function test_delete_ignores_null_and_empty_paths(): void
    {
        $this->avatarService->delete(null);
        $this->avatarService->delete('');

        $this->assertTrue(true);
    }

    public function test_delete_logs_instead_of_throwing_when_storage_fails(): void
    {
        Storage::shouldReceive('delete')->once()->andThrow(new \RuntimeException('disk gone'));
        Log::shouldReceive('warning')->once()->with('Avatar file could not be deleted', ['path' => 'avatars/1/a.png']);

        $this->avatarService->delete('avatars/1/a.png');
    }

    public function test_delete_replaced_keeps_the_file_when_the_path_is_unchanged(): void
    {
        Storage::put('avatars/1/a.png', 'x');

        $this->avatarService->deleteReplaced('avatars/1/a.png', 'avatars/1/a.png');

        Storage::assertExists('avatars/1/a.png');
    }

    public function test_delete_replaced_removes_the_old_file_when_the_path_changed_or_was_cleared(): void
    {
        Storage::put('avatars/1/a.png', 'x');
        Storage::put('avatars/1/b.png', 'x');

        $this->avatarService->deleteReplaced('avatars/1/a.png', 'avatars/1/c.png');
        $this->avatarService->deleteReplaced('avatars/1/b.png', null);

        Storage::assertMissing('avatars/1/a.png');
        Storage::assertMissing('avatars/1/b.png');
    }
}
