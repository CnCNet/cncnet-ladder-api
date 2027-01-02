<?php

namespace App\Http\Controllers;

use App\DataTransferObjects\PlayerActivationResult;
use App\Http\Services\AuthService;
use App\Http\Services\PlayerService;
use App\Models\PlayerActiveHandle;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

class ApiPlayerController extends Controller
{
    private $authService;
    private $playerService;

    public function __construct()
    {
        $this->authService = new AuthService();
        $this->playerService = new PlayerService();
    }

    /**
     * 
     * @param Request $request 
     * @return JsonResponse|void 
     */
    public function getUsernames(Request $request)
    {
        try
        {
            $this->validate($request, [
                'ladderAbbrev' => 'required|string'
            ]);

            # Check we're auth'd
            $user = $this->authService->getUser($request)["user"];
            if ($user == null)
            {
                return response()->json(["message" => "Not authorized"], 403);
            }

            # Check ladder exists
            $ladder = \App\Models\Ladder::where("abbreviation", '=', $request->ladderAbbrev)->first();
            if ($ladder === null)
            {
                return response()->json(["message" => "Ladder does not exist"], 400);
            }

            $response = [];
            $players = $user->usernames()->where("ladder_id", $ladder->id)->get();

            $now = Carbon::now();
            $dateStart = $now->startOfMonth()->toDateTimeString();
            $dateEnd = $now->endOfMonth()->toDateTimeString();
            $activeHandles = \App\Models\PlayerActiveHandle::getUserActiveHandles($user->id, $dateStart, $dateEnd)
                ->where('ladder_id', $ladder->id)
                ->get();

            foreach ($players as $player)
            {
                $player["active"] = $activeHandles->where('player_id', $player->id)->count() > 0;
                $response[] = $player;
            }

            return response()->json($response, 200);
        }
        catch (ValidationException $ex)
        {
            return response()->json(["message" => $ex->getMessage()], 400);
        }
        catch (Exception $ex)
        {
            Log::error("Exception in ApiPlayerController@getUsernames", ['exception' => $ex]);
            return response()->json(["message" => "Something went wrong"], 500);
        }
    }

    /**
     * 
     * @param Request $request 
     * @return JsonResponse|void 
     */
    public function createPlayer(Request $request)
    {
        try
        {
            // Looked up before validation because the name limit depends on the ladder
            $ladder = is_string($request->ladderAbbrev)
                ? \App\Models\Ladder::where("abbreviation", '=', $request->ladderAbbrev)->first()
                : null;
            $maxLength = $ladder?->nicknameMaxLength() ?? \App\Models\Ladder::NICKNAME_MAX_LENGTH;

            $this->validate($request, [
                'username' => 'required|string|min:3|regex:/^[a-zA-Z0-9_\[\]\{\}\^\`\-\\x7c]+$/|max:' . $maxLength, //\x7c = | aka pipe,
                'ladderAbbrev' => 'required|string'
            ]);

            # Check we're auth'd
            $user = $this->authService->getUser($request)["user"];
            if ($user == null)
            {
                return response()->json(["message" => "Not authorized"], 403);
            }

            # Check ladder exists
            $ladderHistory = $ladder?->currentHistory();
            if ($ladder === null || $ladderHistory === null)
            {
                return response()->json(["message" => "Ladder does not exist"], 400);
            }

            // check if they already created a new nick this month
            $recentPlayer = \App\Models\Player::where("user_id", $user->id)
                ->where('ladder_id', $ladder->id)
                ->whereBetween('created_at', [$ladderHistory->starts, $ladderHistory->ends])
                ->count();
            if ($recentPlayer > 0)
            {
                return response()->json(["message" => "You have already created a new nickname this month."], 400);
            }

            $player = $this->playerService->addPlayerToUserAccount($request->username, $user, $ladder->id);
            if ($player == null)
            {
                return response()->json(["message" => "Username has been taken"], 400);
            }

            return response()->json(["message" => "Successfully created"], 200);
        }
        catch (ValidationException $ex)
        {
            Log::warning("ValidationException in ApiPlayerController@createPlayer", ['errors' => $ex->errors()]);
            return response()->json(["message" => $ex->getMessage()], 400);
        }
        catch (Exception $ex)
        {
            Log::error("Exception in ApiPlayerController@createPlayer", ['exception' => $ex]);
            return response()->json(["message" => "Something went wrong"], 500);
        }
    }

    /**
     * 
     * @param Request $request 
     * @return JsonResponse|void 
     */
    public function togglePlayerStatus(Request $request)
    {
        try
        {
            $this->validate($request, [
                'username' => 'required|string', //\x7c = | aka pipe,
                'ladderAbbrev' => 'required|string'
            ]);

            # Check we're auth'd
            $user = $this->authService->getUser($request)["user"];
            if ($user == null)
            {
                return response()->json(["message" => "Not authorized"], 403);
            }

            # Check ladder exists
            $ladder = \App\Models\Ladder::where("abbreviation", '=', $request->ladderAbbrev)->first();
            if ($ladder === null)
            {
                return response()->json(["message" => "Ladder does not exist"], 400);
            }

            // Check request is linked to the auth'd user
            $player = \App\Models\Player::where("username", "=", $request->username)
                ->where("ladder_id", "=", $ladder->id)
                ->where("user_id", "=", $user->id)
                ->first();

            if ($player == null)
            {
                return response()->json(["message" => "You do not own this username"], 400);
            }

            $result = $this->playerService->toggleActiveHandle($player, $ladder);
            switch ($result->status)
            {
                case PlayerActivationResult::DEACTIVATED:
                    return response()->json(["message" => "Username deactivated"], 200);
                case PlayerActivationResult::HAS_GAMES:
                    return response()->json(["message" => "Unable to deactivate username: $player->username because $player->username has played games this month already."], 400);
                case PlayerActivationResult::LIMIT_REACHED:
                    return response()->json(["message" => "You already have an active username, deactivate that username to activate another. The maximum amount of active usernames at one time is $result->limit"], 400);
                default: // ACTIVATED, ALREADY_ACTIVE
                    return response()->json(["message" => $player->username . ' is now active on the ladder. You can now play in Ranked Matches!'], 200);
            }
        }
        catch (ValidationException $ex)
        {
            Log::warning("ValidationException in ApiPlayerController@togglePlayerStatus", ['errors' => $ex->errors()]);
            return response()->json(["message" => $ex->getMessage()], 400);
        }
        catch (Exception $ex)
        {
            Log::error("Exception in ApiPlayerController@togglePlayerStatus", ['exception' => $ex]);
            return response()->json(["message" => "Something went wrong"], 500);
        }
    }
}
