<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MapPolls\StoreMapPollRequest;
use App\Models\Ladder;
use App\Models\MapPoll;
use App\Services\MapPolls\MapPollRefused;
use App\Services\MapPolls\MapPollResults;
use App\Services\MapPolls\MapPollService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Map polls per ladder. Ladder moderators see them; ladder admins also open and close them.
 */
class MapPollController extends Controller
{
    public function __construct(private readonly MapPollService $polls)
    {
    }

    public function index(): RedirectResponse
    {
        $ladder = $this->allowedLadders()->first();
        abort_if($ladder === null, 404);

        return redirect()->route('admin.map-polls.ladder', $ladder->id);
    }

    public function show(int $ladderId)
    {
        $ladder = Ladder::findOrFail($ladderId);
        $user = Auth::user();

        return view('admin.map-polls.index', [
            'ladder' => $ladder,
            'ladders' => $this->allowedLadders(),
            'polls' => MapPoll::where('ladder_id', $ladder->id)->orderByDesc('id')->get(),
            // The same rule as restrict:canAdminLadder on the open and close routes.
            'canManage' => $user->isLadderAdmin($ladder) || $user->isAdmin(),
        ]);
    }

    public function store(StoreMapPollRequest $request, int $ladderId): RedirectResponse
    {
        $ladder = Ladder::findOrFail($ladderId);

        try
        {
            $this->polls->open($ladder, $request->validated('title'), $request->closesAt());
        }
        catch (MapPollRefused $refused)
        {
            return back()->with('error', $refused->getMessage())->withInput();
        }

        return redirect()->route('admin.map-polls.ladder', $ladder->id)->with('success', 'The poll is open.');
    }

    public function close(int $ladderId, int $pollId): RedirectResponse
    {
        $redirect = redirect()->route('admin.map-polls.ladder', $ladderId);

        return $this->polls->close($this->pollFor($ladderId, $pollId))
            ? $redirect->with('success', 'The poll is closed.')
            : $redirect->with('info', 'This poll is already closed.');
    }

    public function results(Request $request, MapPollResults $results, int $ladderId, int $pollId)
    {
        $poll = $this->pollFor($ladderId, $pollId);

        $sort = $request->query('sort');
        $sort = in_array($sort, MapPollResults::SORTS, true) ? $sort : MapPollResults::DEFAULT_SORT;
        $direction = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        return view('admin.map-polls.results', [
            'ladder' => Ladder::findOrFail($ladderId),
            'poll' => $poll,
            'sort' => $sort,
            'direction' => $direction,
            'rows' => $results->rows($poll, $sort, $direction),
            'turnout' => $results->turnout($poll),
            'comments' => $results->comments($poll),
            'stats' => $results->stats($poll),
        ]);
    }

    private function pollFor(int $ladderId, int $pollId): MapPoll
    {
        return MapPoll::where('ladder_id', $ladderId)->findOrFail($pollId);
    }

    /** The non-clan ladders the user moderates, by name. */
    private function allowedLadders(): Collection
    {
        $user = Auth::user();

        return Ladder::query()
            ->when(!$user->isGod(), fn ($q) => $q->whereIn(
                'id',
                $user->ladderAdmins()->where('moderator', true)->pluck('ladder_id')
            ))
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->reject(fn (Ladder $ladder) => $ladder->isClanLadder())
            ->values();
    }
}
