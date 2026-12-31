<?php

namespace App\Services\MapPolls;

use App\Models\Ladder;
use App\Models\MapPoll;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rules for opening and closing map polls.
 */
class MapPollService
{
    /**
     * Opens a poll holding a copy of the valid maps in the ladder's current pool.
     *
     * @throws MapPollRefused
     */
    public function open(Ladder $ladder, string $title, Carbon $closesAt): MapPoll
    {
        return DB::transaction(function () use ($ladder, $title, $closesAt)
        {
            // The lock stops two admins both passing the open poll check.
            $ladder = Ladder::whereKey($ladder->id)->lockForUpdate()->firstOrFail();

            if ($ladder->isClanLadder())
            {
                throw new MapPollRefused('Clan ladders do not have map polls.');
            }

            if (MapPoll::where('ladder_id', $ladder->id)->open()->exists())
            {
                throw new MapPollRefused('This ladder already has an open poll.');
            }

            $pool = $ladder->mapPool;
            if ($pool === null)
            {
                throw new MapPollRefused('This ladder has no map pool.');
            }

            $qmMaps = $pool->maps()->with('map')->get();
            if ($qmMaps->isEmpty())
            {
                throw new MapPollRefused("This ladder's map pool has no valid maps.");
            }

            $poll = MapPoll::create([
                'ladder_id' => $ladder->id,
                'map_pool_id' => $pool->id,
                'title' => $title,
                'closes_at' => $closesAt,
            ]);

            foreach ($qmMaps as $qmMap)
            {
                $poll->maps()->create([
                    'qm_map_id' => $qmMap->id,
                    'bit_idx' => $qmMap->bit_idx,
                    'name' => $qmMap->description ?: (string) $qmMap->map?->name,
                    'image_path' => $qmMap->map?->image_path ?: null,
                ]);
            }

            return $poll;
        }, 3);
    }

    /** Closes a poll early. False when it is already closed. */
    public function close(MapPoll $poll): bool
    {
        return DB::transaction(function () use ($poll)
        {
            $locked = MapPoll::whereKey($poll->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isOpen())
            {
                return false;
            }

            $locked->closed_at = now();
            $locked->save();

            return true;
        }, 3);
    }
}
