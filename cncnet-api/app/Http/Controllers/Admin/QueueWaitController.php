<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Services\QueueWaitStatsService;
use App\Models\Ladder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Queue waits per ladder. Site staff see every ladder; ladder admins and moderators their own.
 */
class QueueWaitController extends Controller
{
    public function __construct(private QueueWaitStatsService $stats)
    {
    }

    public function index()
    {
        $ladder = $this->allowedLadders()->first();
        if ($ladder === null)
        {
            abort(404);
        }

        return redirect()->route('admin.queue-wait.ladder', $ladder->id);
    }

    public function show(Request $request, int $ladderId)
    {
        $ladder = $this->ladderFor($ladderId);

        $period = $request->query('period');
        if (!in_array($period, array_keys(QueueWaitStatsService::PERIODS), true))
        {
            $period = QueueWaitStatsService::DEFAULT_PERIOD;
        }

        return view('admin.queue-wait', [
            'ladder' => $ladder,
            'ladders' => $this->allowedLadders(),
            'period' => $period,
            'summary' => $this->stats->summary($ladder, $period),
            'waiting' => $this->stats->waitingNow($ladder),
            'matches' => $this->stats->recentMatches($ladder, $period)->withQueryString(),
            'gaveUp' => $this->stats->gaveUp($ladder, $period)->withQueryString(),
        ]);
    }

    public function waiting(int $ladderId)
    {
        return view('admin.queue-wait._waiting', [
            'waiting' => $this->stats->waitingNow($this->ladderFor($ladderId)),
        ]);
    }

    /** The ladders the user may see, most active first. */
    private function allowedLadders()
    {
        $ladderIds = Auth::user()->moderatedLadderIds();
        if ($ladderIds !== null && count($ladderIds) === 0)
        {
            abort(401);
        }

        $ladders = Ladder::query()
            ->when($ladderIds !== null, fn ($q) => $q->whereIn('id', $ladderIds))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return $this->stats->sortByActivity($ladders);
    }

    private function ladderFor(int $ladderId): Ladder
    {
        $ladderIds = Auth::user()->moderatedLadderIds();
        if ($ladderIds !== null && !in_array($ladderId, array_map('intval', $ladderIds), true))
        {
            abort(401);
        }

        return Ladder::findOrFail($ladderId);
    }
}
