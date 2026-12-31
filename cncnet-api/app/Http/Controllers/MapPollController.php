<?php

namespace App\Http\Controllers;

use App\Http\Requests\MapPolls\SaveMapPollBallotRequest;
use App\Models\MapPoll;
use App\Services\MapPolls\MapPollRefused;
use App\Services\MapPolls\MapPollService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The voting side of map polls. The rankings page that links here is publicly cached, so
 * everything that depends on who is looking is served from here.
 */
class MapPollController extends Controller
{
    public function __construct(private readonly MapPollService $polls)
    {
    }

    public function show(Request $request, int $pollId)
    {
        $poll = MapPoll::with('ladder', 'maps')->find($pollId);
        $user = $request->user();
        abort_if($poll === null || !$poll->ladder->allowedToView($user), 404);

        $refusal = $this->polls->refusalReason($poll, $user);
        $ballot = $refusal === null ? $this->polls->ballotFor($poll, $user) : null;
        $votes = $ballot?->votes ?? collect();

        return view('map-polls.show', [
            'poll' => $poll,
            'refusal' => $refusal?->getMessage(),
            'hasBallot' => $ballot !== null,
            'likes' => $votes->where('is_like', true)->pluck('map_poll_map_id')->all(),
            'dislikes' => $votes->where('is_like', false)->pluck('map_poll_map_id')->all(),
            'comment' => $ballot?->comment,
        ]);
    }

    public function saveBallot(SaveMapPollBallotRequest $request, int $pollId): RedirectResponse
    {
        $redirect = redirect()->route('map-polls.show', $pollId);

        try
        {
            $this->polls->saveBallot(
                $request->poll(),
                $request->user(),
                $request->validated('likes', []),
                $request->validated('dislikes', []),
                $request->validated('comment')
            );
        }
        catch (MapPollRefused $refused)
        {
            return $redirect->with('error', $refused->getMessage())->withInput();
        }

        return $redirect->with('success', 'Your votes are saved. You can change them until the poll closes.');
    }
}
