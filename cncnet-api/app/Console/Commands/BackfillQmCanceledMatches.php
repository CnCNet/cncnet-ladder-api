<?php

namespace App\Console\Commands;

use App\Http\Services\QmCanceledMatchService;
use App\Models\QmCanceledMatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off backfill for qm_canceled_matches rows written before load aborts were tracked:
 * merges duplicate rows of a match into one, reclassifies detector rows (failed_launch / empty reason)
 * from the match states and rebuilds player_data with the players who quit and the last known state.
 * Safe to re-run: unchanged rows are not saved.
 */
class BackfillQmCanceledMatches extends Command
{
    protected $signature = 'qm:backfill-canceled-matches
                            {--days=31 : Only process rows created within this many days}
                            {--chunk=500 : Rows per chunk}
                            {--dry-run : Report what would change without writing}';

    protected $description = 'Merges duplicate canceled matches, reclassifies detector rows and rebuilds player data';

    public function handle(QmCanceledMatchService $service): int
    {
        $since = now()->subDays((int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');

        $mergedMatches = 0;
        $deletedRows = 0;
        $reclassified = 0;
        $rebuilt = 0;

        // Merge duplicates: matches with a row in the window and more than one row in total
        $duplicateMatchIds = QmCanceledMatch::whereIn('qm_match_id', function ($query) use ($since) {
                $query->select('qm_match_id')
                    ->from('qm_canceled_matches')
                    ->where('created_at', '>=', $since);
            })
            ->groupBy('qm_match_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('qm_match_id');

        foreach ($duplicateMatchIds as $matchId)
        {
            DB::transaction(function () use ($matchId, $dryRun, &$mergedMatches, &$deletedRows) {
                // All rows of the match, also those older than the window, so the oldest row is kept
                $rows = QmCanceledMatch::where('qm_match_id', $matchId)
                    ->orderBy('id')
                    ->get();

                if ($rows->count() < 2)
                {
                    return;
                }

                $keep = $rows->first();
                $canceledRows = $rows->where('reason', QmCanceledMatch::REASON_PLAYER_CANCELED);

                if ($canceledRows->isNotEmpty() && !$dryRun)
                {
                    $cancelers = $canceledRows
                        ->flatMap(fn($row) => array_filter(explode(',', (string) $row->canceled_by_usernames)))
                        ->unique()
                        ->values()
                        ->all();

                    $keep->reason = QmCanceledMatch::REASON_PLAYER_CANCELED;
                    $keep->player_id = $canceledRows->first()->player_id;
                    $keep->canceled_by_usernames = empty($cancelers) ? null : implode(',', $cancelers);
                    $keep->save();
                }

                $mergedMatches++;
                $deletedRows += $rows->count() - 1;

                if (!$dryRun)
                {
                    QmCanceledMatch::whereIn('id', $rows->slice(1)->pluck('id'))->delete();
                }
            });
        }

        // Reclassify and rebuild
        QmCanceledMatch::where('created_at', '>=', $since)
            ->with(['qmMatch.map.map', 'qmMatch.players.player'])
            ->chunkById((int) $this->option('chunk'), function ($rows) use ($service, $dryRun, &$reclassified, &$rebuilt) {
                $states = $service->loadStates($rows->pluck('qm_match_id')->unique()->all());

                $recoveredIds = [];
                foreach ($rows as $row)
                {
                    if ($row->qmMatch)
                    {
                        $recoveredIds = array_merge($recoveredIds, $service->recoveredPlayerIds($row->qmMatch, $states->get($row->qm_match_id, collect())));
                    }
                }
                $usernames = $service->loadUsernames(array_values(array_unique($recoveredIds)));

                foreach ($rows as $row)
                {
                    $qmMatch = $row->qmMatch;
                    if (!$qmMatch)
                    {
                        continue;
                    }

                    $matchStates = $states->get($row->qm_match_id, collect());
                    $playerData = $service->buildPlayerData($qmMatch, $matchStates, $usernames);
                    if (empty($playerData))
                    {
                        $playerData = $row->player_data ?? [];
                    }

                    $isDetectorRow = $row->reason === '' || $row->reason === null
                        || in_array($row->reason, QmCanceledMatch::DETECTOR_REASONS, true);
                    $newReason = $isDetectorRow ? $service->classify($qmMatch, $matchStates) : null;

                    $cancelers = $row->reason === QmCanceledMatch::REASON_PLAYER_CANCELED
                        ? array_values(array_filter(explode(',', (string) $row->canceled_by_usernames)))
                        : [];

                    $oldReason = $row->reason;
                    $service->applyToRow($row, $qmMatch, $playerData, $cancelers, $newReason);

                    if (!$row->isDirty(['reason', 'player_data', 'canceled_by_usernames', 'affected_player_usernames']))
                    {
                        continue;
                    }

                    $rebuilt++;
                    if ($row->reason !== $oldReason)
                    {
                        $reclassified++;
                    }

                    if (!$dryRun)
                    {
                        $row->save();
                    }
                }
            });

        if ($dryRun)
        {
            $this->info("would merge {$mergedMatches} matches (delete {$deletedRows} rows), reclassify {$reclassified}, rebuild {$rebuilt}");
        }
        else
        {
            $this->info("merged {$mergedMatches} matches (deleted {$deletedRows} rows), reclassified {$reclassified}, rebuilt {$rebuilt}");
        }

        return 0;
    }
}
