<?php

namespace App\Http\Controllers;

use App\Http\Requests\MatchReports\StoreMatchReportMessageRequest;
use App\Http\Requests\MatchReports\StoreMatchReportRequest;
use App\Models\Game;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\MatchReportThread;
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

    /** Ladder mods only. The ladder's switch is not checked, so old reports stay visible. */
    public function moderation(Request $request, int $gameId): JsonResponse
    {
        $game = Game::with('ladderHistory.ladder')->find($gameId);
        $ladder = $game?->ladderHistory?->ladder;
        abort_if($ladder === null, 404, 'Match not found.');
        abort_unless($request->user()->isLadderMod($ladder), 403, 'You do not moderate this ladder.');

        $reports = MatchReport::with(['messages', 'reportedPlayer'])->where('game_id', $gameId)->orderBy('id')->get();
        $reporters = User::whereIn('id', $reports->pluck('user_id'))->get()->keyBy('id');
        $notes = MatchReportMessage::where('kind', MatchReportMessage::KIND_WASHED)
            ->whereIn('match_report_thread_id', MatchReportThread::where('game_id', $gameId)->select('id'))
            ->orderBy('id')
            ->get();

        return response()->json([
            'reports' => $reports->map(function (MatchReport $report) use ($reporters)
            {
                $reporter = $reporters->get($report->user_id);

                return [
                    'tag' => $report->tagLabel(),
                    'reported_player' => $report->reportedPlayer?->username,
                    'reporter' => ['id' => $report->user_id, 'name' => $reporter?->alias() ?: $reporter?->name],
                    'is_anonymous' => $report->is_anonymous,
                    'created_at' => $report->created_at,
                    'messages' => $report->messages->map(fn ($message) => $this->messageFor($message)),
                ];
            }),
            'notes' => $notes->map(fn ($message) => $this->messageFor($message)),
        ]);
    }

    private function messageFor(MatchReportMessage $message): array
    {
        return [
            'kind' => $message->kind,
            'body' => $message->body,
            'created_at' => $message->created_at,
            'status' => $message->status(),
            'last_error' => $message->last_error,
        ];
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
                'discord_url' => $this->reports->discordUrl($report),
            ],
            'players' => $this->reports->players($game)
                ->map(fn ($username, $id) => ['id' => $id, 'username' => $username])
                ->values(),
        ];
    }
}
