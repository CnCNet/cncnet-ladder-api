<?php

namespace App\Http\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Facades\Image;
use Throwable;

/**
 * Single place that writes and deletes avatar files (users and clans) on the default disk.
 */
class AvatarService
{
    /** Avatar upload limit in KB, used by validation rules and the settings page text. */
    public const MAX_SIZE_KB = 2000;

    public const ROOT = 'avatars';

    /**
     * Stores an avatar under $dir (e.g. "avatars/12") and returns its path.
     * GIFs are kept as uploaded (animation preserved); other images become a 300x300 PNG.
     * The file name is a content hash, so re-uploading the same image yields the same path.
     */
    public function store(UploadedFile $file, string $dir): string
    {
        if ($file->getMimeType() === 'image/gif')
        {
            $contents = $file->get();
            $path = "{$dir}/" . md5($contents) . '.gif';
            Storage::put($path, $contents, 'public');
            return $path;
        }

        $avatar = Image::make($file->getRealPath())->resize(300, 300)->encode('png');
        $path = "{$dir}/" . md5($avatar->__toString()) . '.png';
        Storage::put($path, $avatar);
        return $path;
    }

    /** Deletes an avatar file. Never throws; failures are logged. */
    public function delete(?string $path): void
    {
        if (!$path || !str_starts_with($path, self::ROOT . '/') || str_contains($path, '..'))
        {
            return;
        }

        try
        {
            Storage::delete($path);
        }
        catch (Throwable $e)
        {
            Log::warning('Avatar file could not be deleted', ['path' => $path]);
        }
    }

    /**
     * Deletes the previous avatar once a new one has been saved.
     * Call after the DB write succeeded; a no-op when the path did not change.
     */
    public function deleteReplaced(?string $oldPath, ?string $newPath): void
    {
        if ($oldPath && $oldPath !== $newPath)
        {
            $this->delete($oldPath);
        }
    }
}
