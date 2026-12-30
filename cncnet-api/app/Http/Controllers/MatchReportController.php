<?php

namespace App\Http\Controllers;

use App\Http\Requests\MatchReports\StoreMatchReportMessageRequest;
use App\Http\Requests\MatchReports\StoreMatchReportRequest;
use App\Models\Game;
use App\Models\User;
use App\Services\MatchReports\MatchReportRefused;
use App\Services\MatchReports\MatchReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Per-user side of match reports. The game page is publicly cached, so everything that depends on
 * who is looking is served from here.
 */
class MatchReportController extends Controller
{
    public function __construct(private readonly MatchReportService $reports)
    {
    }

    public function state(Request $request, int $gameId): JsonResponse
    {
        $user = $request->user();
        if ($user === null)
        {
            return response()->json([
                'authenticated' => false,
                'login_url' => route('match-reports.login', $gameId),
            ]);
        }

        $game = $this->reports->findReportableGame($gameId, $user);
        abort_if($game === null, 404, 'This match cannot be reported.');

        return response()->json($this->stateFor($game, $user));
    }

    /** Behind the auth middleware, so signing in leads back to the match. */
    public function login(int $gameId): RedirectResponse
    {
        $game = Game::with('ladderHistory.ladder')->find($gameId);
        $history = $game?->ladderHistory;
        abort_if($history?->ladder === null, 404);

        return redirect()->route('ladder.game', [$history->short, $history->ladder->abbreviation, $game->id]);
    }

    public function store(StoreMatchReportRequest $request): JsonResponse
    {
        try
        {
            $this->reports->submit($request->game(), $request->user(), $request->validated());
        }
        catch (MatchReportRefused $refused)
        {
            return $this->refused($refused);
        }

        return response()->json($this->stateFor($request->game(), $request->user()), 201);
    }

    public function storeMessage(StoreMatchReportMessageRequest $request): JsonResponse
    {
        try
        {
            $this->reports->addMessage($request->game(), $request->user(), $request->validated());
        }
        catch (MatchReportRefused $refused)
        {
            return $this->refused($refused);
        }

        return response()->json($this->stateFor($request->game(), $request->user()), 201);
    }

    private function refused(MatchReportRefused $refused): JsonResponse
    {
        return response()->json(['message' => $refused->getMessage()], $refused->status);
    }

    /** Describes only the caller's own account group. */
    private function stateFor(Game $game, User $user): array
    {
        $report = $this->reports->reportFor($game, $user);
        $refusal = $this->reports->refusalReason($game, $user) ?? $this->reports->limitReason($user, $report);

        return [
            'authenticated' => true,
            'csrf_token' => csrf_token(),
            'can_submit' => $refusal === null,
            'reason' => $refusal?->getMessage(),
            'report' => $report === null ? null : [
                'tag' => $report->tagLabel(),
                'is_anonymous' => $report->is_anonymous,
                'messages_left' => max(0, MatchReportService::MAX_MESSAGES_PER_REPORT - $report->messages()->count()),
            ],
            'players' => $this->reports->players($game)
                ->map(fn ($username, $id) => ['id' => $id, 'username' => $username])
                ->values(),
        ];
    }
}
