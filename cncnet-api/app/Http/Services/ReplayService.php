<?php

namespace App\Http\Services;

use App\Http\Services\Replay\ReplayCanonical;
use App\Http\Services\Replay\ReplayChat;
use App\Http\Services\Replay\ReplayFileReader;
use App\Http\Services\Replay\ReplayStatsBuilder;
use App\Jobs\Qm\BuildReplayStatsJob;
use App\Models\GameReplay;
use App\Models\GameReplayChat;
use App\Models\GameReplaySeals;
use App\Models\GameReplayStats;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReplayService
{
    // First bytes of a replay file - Magic 0x50525259 (YRRP) used by BOTH RA2 and RA1
    private const MAGIC = "YRRP";
    private const SUPPORTED_VERSION = 1;

    private function disk()
    {
        return Storage::disk(config("replays.disk"));
    }

    public function maxUploadBytes(): int
    {
        return (int) config("replays.max_upload_mb") * 1024 * 1024;
    }

    public function maxTotalBytes(): int
    {
        return (int) config("replays.max_total_mb") * 1024 * 1024;
    }

    /**
     * Total bytes currently accounted for by stored replays.
     */
    public function totalStoredBytes(): int
    {
        return (int) GameReplay::sum("file_size");
    }

    /**
     * Checks the replay magic and format version rather than the reported MIME type or extension,
     * neither of which the uploader can be trusted on.
     * Both RA1 and RA2 use the YRRP (0x50525259) magic bytes.
     */
    public function looksLikeReplay(?UploadedFile $file): bool
    {
        if ($file === null || !$file->isValid())
        {
            return false;
        }

        $handle = @fopen($file->getRealPath(), "rb");
        if ($handle === false)
        {
            return false;
        }

        $head = fread($handle, 8);
        fclose($handle);

        if ($head === false || strlen($head) < 8 || substr($head, 0, 4) !== self::MAGIC)
        {
            return false;
        }

        return unpack("V", substr($head, 4, 4))[1] === self::SUPPORTED_VERSION;
    }

    /**
     * Stores an uploaded replay, replacing any existing replay for the same game and player.
     */
    public function storeReplay(int $gameId, int $playerId, int $userId, UploadedFile $file): GameReplay
    {
        // Read first 4 bytes to determine if this is RA1 or RA2 replay
        $isRa1 = $this->isRa1ReplayFile($file);
        // Randomised name rather than one derived from game/player ids, so replay files cannot be
        // enumerated if the storage root is ever served directly by mistake.
        $filename = Str::random(40) . ".yrrp";
        $directory = config("replays.directory");

        $this->disk()->putFileAs($directory, $file, $filename);

        // A re-upload supersedes the previous file. Remove the old one from disk first, otherwise
        // it would be orphaned and never counted against budget.
        $existing = GameReplay::where("game_id", $gameId)->where("player_id", $playerId)->first();
        if ($existing !== null)
        {
            $this->deleteFile($existing);
        }

        $replay = GameReplay::updateOrCreate(
            ["game_id" => $gameId, "player_id" => $playerId],
            [
                "user_id"   => $userId,
                "filename"  => $filename,
                "file_size" => $file->getSize(),
                "is_ra1"    => $isRa1,
            ]
        );

        $this->enforceStorageBudget();

        // The seals and, if this copy is the game's best so far, the statistics:
        // For RA1 replays, skip seal verification and stats analysis
        if (!$isRa1) {
            BuildReplayStatsJob::dispatch($replay->id);
        }

        return $replay;
    }

    private function isRa1ReplayFile(UploadedFile $file): bool
    {
        if ($file === null || !$file->isValid())
        {
            return false;
        }

        $handle = @fopen($file->getRealPath(), "rb");
        if ($handle === false)
        {
            return false;
        }

        // Read first 4 bytes to check magic
        $head = @fread($handle, 4);
        fclose($handle);

        // RA1 and RA2 both use YRRP (0x50525259) magic bytes
        // The difference is in the game logic, not the file format
        // RA1 replays have is_ra1 flag set in database
        return $head !== false && strlen($head) >= 4 && substr($head, 0, 4) === self::MAGIC;
    }

    /**
     * Deletes oldest-first until stored replays fit within the configured budget. Runs after each
     * upload rather than on a schedule, so the budget cannot be exceeded for long.
     */
    public function enforceStorageBudget(): void
    {
        $budget = $this->maxTotalBytes();
        if ($budget <= 0)
        {
            return;
        }

        $total = $this->totalStoredBytes();
        if ($total <= $budget)
        {
            return;
        }

        Log::info("ReplayService: replay storage at {$total} bytes exceeds budget of {$budget} bytes, evicting oldest.");

        // Chunked oldest-first so a large backlog cannot load every row into memory at once.
        GameReplay::orderBy("created_at", "asc")->orderBy("id", "asc")
            ->chunkById(100, function ($replays) use (&$total, $budget)
            {
                foreach ($replays as $replay)
                {
                    if ($total <= $budget)
                    {
                        return false;
                    }

                    $total -= (int) $replay->file_size;
                    $this->deleteFile($replay);
                    $replay->delete();
                    GameReplayStats::where("game_replay_id", $replay->id)->update(["game_replay_id" => null]);
                }

                return true;
            });
    }

    /**
     * Removes a replay's file from disk. The database row is handled separately so a missing file
     * never blocks the row being replaced or deleted.
     */
    private function deleteFile(GameReplay $replay): void
    {
        $path = config("replays.directory") . "/" . $replay->filename;

        try
        {
            if ($this->disk()->exists($path))
            {
                $this->disk()->delete($path);
            }
        }
        catch (\Exception $ex)
        {
            Log::warning("ReplayService: could not delete replay file {$path}: " . $ex->getMessage());
        }
    }

    /**
     * Absolute path of a stored replay, or null when the file is missing.
     */
    public function replayPath(GameReplay $replay): ?string
    {
        $path = config("replays.directory") . "/" . $replay->filename;

        if (!$this->disk()->exists($path))
        {
            return null;
        }

        return $this->disk()->path($path);
    }

    /**
     * Filename offered to the browser. Includes game and player so several downloads stay
     * distinguishable, and uses the .yrrp extension the client lists replays by.
     */
    public function downloadName(GameReplay $replay): string
    {
        $playerName = optional($replay->player)->username ?? "player{$replay->player_id}";
        $safeName = preg_replace("/[^A-Za-z0-9_\-"]/", "_", $playerName);

        return "replay_game{$replay->game_id}_{$safeName}.yrrp";
    }
}
