<?php

namespace App\Console\Commands;

use App\Http\Services\AvatarService;
use App\Models\Clan;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneOrphanAvatars extends Command
{
    protected $signature = 'avatars:prune-orphans {--dry-run : List what would be deleted without deleting}';

    protected $description = 'Delete avatar files that no user or clan references';

    /** Files newer than this are skipped so an upload in flight is never removed. */
    private const GRACE_SECONDS = 3600;

    public function handle(AvatarService $avatarService): int
    {
        $referenced = User::whereNotNull('avatar_path')->pluck('avatar_path')
            ->merge(Clan::whereNotNull('avatar_path')->pluck('avatar_path'))
            ->flip();

        $dry = $this->option('dry-run');
        $count = 0;

        foreach (Storage::allFiles(AvatarService::ROOT) as $path)
        {
            if ($referenced->has($path) || Storage::lastModified($path) > time() - self::GRACE_SECONDS)
            {
                continue;
            }

            $count++;
            $dry ? $this->line("Would delete {$path}") : $avatarService->delete($path);
        }

        $this->info(($dry ? 'Orphans found: ' : 'Orphans deleted: ') . $count);
        return self::SUCCESS;
    }
}
