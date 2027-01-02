<?php

namespace App\Http\Controllers;

use App\DataTransferObjects\PlayerActivationResult;
use App\Http\Services\AvatarService;
use App\Http\Services\LadderService;
use App\Http\Services\PlayerService;
use App\Models\EmailVerification;
use App\Models\Ladder;
use App\Models\PlayerActiveHandle;
use App\Models\User;
use App\Rules\EmojiString;
use App\Services\Account\AccountDeletionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Models\UserSettings;

class AccountController extends Controller
{
    /** Tabs on /account/settings, in order. 'observer' is shown only to observers. */
    public const ACCOUNT_SETTINGS_TABS = [
        'profile' => 'Profile',
        'social' => 'Social',
        'quick-match' => 'Quick Match',
        'observer' => 'Observer',
        'account' => 'Account',
    ];

    /** Checkbox settings on user_settings; each form sends a hidden 0 before its checkbox. */
    private const BOOLEAN_SETTINGS = [
        'is_anonymous',
        'match_ai',
        'disabledPointFilter',
        'match_any_map',
        'skip_score_screen',
    ];

    private const SOCIAL_FIELDS = ['twitch_profile', 'discord_profile', 'youtube_profile'];

    private $playerService;
    private $ladderService;

    public function __construct(private AvatarService $avatarService)
    {
        $this->playerService = new PlayerService();
        $this->ladderService = new LadderService();
    }

    public function getAccountIndex(Request $request)
    {
        $user = \Auth::user();
        $user->ip_address_id = \App\Models\IpAddress::getID(isset($_SERVER["HTTP_CF_CONNECTING_IP"])
            ? $_SERVER["HTTP_CF_CONNECTING_IP"]
            : $request->getClientIp());

        \App\Models\IpAddressHistory::addHistory($user->id, $user->ip_address_id);
        $user->save();

        return view(
            "auth.account",
            array(
                "user" => $user,
                "userSettings" => $user->userSettings,
                "ladders" => $this->ladderService->getLatestLadders(),
                "clan_ladders" => $this->ladderService->getLatestClanLadders(),
                "private_ladders" => $this->ladderService->getLatestPrivateLadderHistory($user)
            )
        );
    }

    public function getLadderAccountIndex(Request $request, $ladderAbbrev)
    {
        $ladders = $this->ladderService->getLatestLadders();
        $clan_ladders =  $this->ladderService->getLatestClanLadders();
        $ladder = \App\Models\Ladder::where('abbreviation', '=', $ladderAbbrev)->first();
        $user = $request->user();
        $players = $user->usernames()->where("ladder_id", '=', $ladder->id)
            ->orderBy("ladder_id", "DESC")
            ->orderBy("id", "DESC")
            ->get();

        $date = \Carbon\Carbon::now();
        $start = $date->startOfMonth()->toDateTimeString();
        $end = $date->endOfMonth()->toDateTimeString();

        $activeHandles = \App\Models\PlayerActiveHandle::getUserActiveHandles($user->id, $start, $end)->where('ladder_id', $ladder->id)->get();

        //grab active players who are not in a clan
        $activePlayersNotInAClan = [];
        foreach ($activeHandles as $activeHandle)
        {
            if ($activeHandle->player->clanPlayer == null)
            {
                $activePlayersNotInAClan[] = $activeHandle;
            }
        }

        //grab clan players
        $clanPlayers = $players->filter(function ($player)
        {
            return $player->clanPlayer !== null;
        })
            ->map(function ($player)
            {
                return $player->clanPlayer;
            });

        //grab any clan invitations
        $invitations = $players->filter(function ($player)
        {
            return $player->clanInvitations->count() > 0;
        })
            ->map(function ($player)
            {
                return $player->clanInvitations;
            })
            ->collapse();

        $myOldClans = [];

        foreach ($players as $player)
        {
            $results = \App\Models\Clan::where('ex_player_id', $player->id)->get();

            foreach ($results as $result)
            {
                $result['playerName'] = \App\Models\Player::where('id', $result->ex_player_id)->first()->username;
                $myOldClans[] = $result;
            }
        }

        return view("auth.ladder-account", compact(
            'ladders',
            'clan_ladders',
            'ladder',
            'user',
            'players',
            'activeHandles',
            'activePlayersNotInAClan',
            'myOldClans',
            'clanPlayers',
            'invitations'
        ));
    }

    public function rename(Request $request)
    {
        $this->validate($request, ['name' => 'required|string|regex:/^[a-zA-Z0-9_\[\]\{\}\^\`\-\\x7c]+$/|max:11|unique:users']);

        $user = \App\Models\User::find($request->id);

        if ($request->user()->id == $user->id || $request->user()->isGod())
        {
            $user->name = $request->name;
            $user->save();
            $request->session()->flash('success', "Sucessfully updated.");
            return redirect()->back();
        }
        else
        {
            $request->session()->flash('error', "Unable to change to that username.");
            return redirect()->back();
        }
    }

    public function createUsername(Request $request, $ladderAbbrev)
    {
        $ladder = \App\Models\Ladder::where('abbreviation', '=', $ladderAbbrev)->first();
        $maxLength = $ladder?->nicknameMaxLength() ?? \App\Models\Ladder::NICKNAME_MAX_LENGTH;

        $this->validate($request, [
            'username' => 'required|string|regex:/^[a-zA-Z0-9_\[\]\{\}\^\`\-\\x7c]+$/|max:' . $maxLength, //\x7c = | aka pipe
        ]);

        if ($ladder === null)
        {
            $request->session()->flash('error', 'Ladder Not Found.');
            return redirect()->back();
        }

        $user = \Auth::user();
        $player = $this->playerService->addPlayerToUserAccount($request->username, $user, $ladder->id);

        if ($player == null)
        {
            $request->session()->flash('error', 'This username has been taken');
            return redirect()->back();
        }

        // If we're creating a username for the first time for this ladder type
        $isNewUser = \App\Models\Player::where("user_id", $user->id)
            ->where("ladder_id", $ladder->id)
            ->count();

        if ($isNewUser == 1)
        {
            PlayerActiveHandle::setPlayerActiveHandle($ladder->id, $player->id, $user->id);
        }

        if ($player == null)
        {
            $request->session()->flash('error', 'This username has been taken');
            return redirect()->back();
        }

        $request->session()->flash('success', 'Username created!');
        return redirect()->back();
    }

    public function toggleUsernameStatus(Request $request, $ladderAbbrev)
    {
        $this->validate($request, [
            'username' => 'required|string',
        ]);

        $user = \Auth::user();
        $ladder = \App\Models\Ladder::where("abbreviation", $ladderAbbrev)->first();

        if ($user == null || $ladder == null)
        {
            return redirect()->back();
        }

        $username = $request->username;

        // Check request is linked to the auth'd user
        $player = \App\Models\Player::where("username", "=", $username)
            ->where("ladder_id", "=", $ladder->id)
            ->where("user_id", "=", $user->id)
            ->first();

        if ($player == null)
        {
            $request->session()->flash('error', 'Unknown error');
            return;
        }

        $result = (new PlayerService())->toggleActiveHandle($player, $ladder);
        switch ($result->status)
        {
            case PlayerActivationResult::DEACTIVATED:
                $request->session()->flash('success', $player->username . ' is now inactive');
                break;
            case PlayerActivationResult::HAS_GAMES:
                $request->session()->flash('error', "Unable to deactive player $player->username because $player->username has played games this month already.");
                break;
            case PlayerActivationResult::LIMIT_REACHED:
                $request->session()->flash('error', "You already have an active user, deactivate that user to activate another. The maximum amount of active players is $result->limit");
                break;
            default: // ACTIVATED, ALREADY_ACTIVE
                $request->session()->flash('success', $player->username . ' is now active on the ladder. You can now play in Ranked Matches!');
                break;
        }

        return redirect()->back();
    }

    public function getNewVerification(Request $request)
    {
        return view('auth.verify');
    }

    public function createNewVerification(Request $request)
    {
        $user = $request->user();
        if ($user->email_verified)
        {
            $request->session()->flash('failure', 'Your email is already verified');
            return redirect()->back();
        }

        $user->sendNewVerification();

        $request->session()->flash('success', 'Email Verification Code Sent to ' . $user->email);
        return redirect()->back();
    }

    public function verifyEmail(Request $request, $verify_token = null)
    {
        $user = $request->user();
        $ev = EmailVerification::where('token', '=', $verify_token)->first();

        if ($ev !== null && $ev->user_id == $user->id)
        {
            $user->email_verified = true;
            $ev->delete();
            $user->save();
            $request->session()->flash('success', 'Your email has been Verified');
        }

        return redirect()->back();
    }

    public function getUserSettings(Request $request)
    {
        $user = Auth::user();

        $tabs = self::ACCOUNT_SETTINGS_TABS;
        if (!$user->isObserver())
        {
            unset($tabs['observer']);
        }

        // is_string guards against ?tab[]=x. Only a whitelisted key is ever rendered.
        $requested = $request->query('tab');
        $activeTab = is_string($requested) && array_key_exists($requested, $tabs) ? $requested : 'profile';

        // Constructor defaults (match_ai = true, ...) when the user has no row yet. Not saved here.
        $userSettings = $user->userSettings ?? new UserSettings();
        $avatarMaxKb = AvatarService::MAX_SIZE_KB;

        $deletionScheduledFor = app(AccountDeletionService::class)->pendingUntil($user);

        $tierService = app(\App\Http\Services\TeamMapTierUnlockService::class);
        $teamMapUnlockProgress = Ladder::where('private', false)
            ->whereHas('qmLadderRules', fn ($q) => $q->where('team_map_unlock_games', '>', 0))
            ->with('qmLadderRules')->orderBy('name')->get()
            ->map(fn ($ladder) => (object) [
                'name' => $ladder->name,
                'threshold' => (int) $ladder->qmLadderRules->team_map_unlock_games,
                'games' => $tierService->countLifetimeGames($ladder, collect([$user]))[$user->id] ?? 0,
            ]);

        [$limited2v2Ladders, $locked2v2Ladders] = $this->flagged2v2Ladders($userSettings);

        return view('auth.account-settings', compact('user', 'userSettings', 'tabs', 'activeTab', 'avatarMaxKb', 'deletionScheduledFor', 'teamMapUnlockProgress', 'limited2v2Ladders', 'locked2v2Ladders'));
    }

    /**
     * Public 2v2 ladders split into those with limited matchmaking and those locked for a flagged user.
     * Both are empty when the user is not flagged.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection}
     */
    private function flagged2v2Ladders(UserSettings $userSettings): array
    {
        if (!$userSettings->isRanked2v2Locked())
        {
            return [collect(), collect()];
        }

        return Ladder::where('ladder_type', Ladder::TWO_VS_TWO)
            ->where('private', false)
            ->whereHas('qmLadderRules')
            ->with('qmLadderRules')
            ->orderBy('name')
            ->get()
            ->partition(fn (Ladder $ladder) => $ladder->restrictedEloRange() > 0)
            ->all();
    }

    /**
     * Schedules the account (and its duplicate group) for anonymization after the grace period.
     */
    public function requestDeletion(Request $request, AccountDeletionService $service)
    {
        $user = Auth::user();

        $pending = $service->pendingUntil($user);
        if ($pending)
        {
            $request->session()->flash('info', 'Your account is already scheduled for deletion on ' . $pending->copy()->utc()->format('Y-m-d H:i') . ' UTC.');
            return redirect()->back();
        }

        $request->validate([
            'password' => ['required', 'current_password:web'],
            'confirm_deletion' => ['accepted'],
        ], [
            'confirm_deletion.accepted' => 'Please confirm that you want to delete your account.',
        ]);

        $date = $service->request($user);

        $request->session()->flash(
            'success',
            'Your account is scheduled for deletion on ' . $date->copy()->utc()->format('Y-m-d H:i') . ' UTC. ' .
            'Log in before then and press "Cancel deletion" if you change your mind.'
        );

        return redirect('/account/settings?tab=account');
    }

    public function cancelDeletion(Request $request, AccountDeletionService $service)
    {
        $user = Auth::user();

        if ($service->pendingUntil($user))
        {
            $service->cancel($user);
            $request->session()->flash('success', 'Account deletion has been cancelled.');
        }

        return redirect()->back();
    }

    /**
     * Saves the account settings. Each settings tab posts its own form, so this is a partial update:
     * only the fields present in the request are written. All checks run in one validate() call first,
     * so nothing is written when any of them fails.
     */
    public function updateUserSettings(Request $request)
    {
        $user = Auth::user();

        $notUrl = function (string $attribute, $value, Closure $fail)
        {
            if (filter_var($value, FILTER_VALIDATE_URL))
            {
                $fail("URL's are not allowed, enter usernames only");
            }
        };

        $request->validate([
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif', 'max:' . AvatarService::MAX_SIZE_KB],
            'twitch_profile' => ['nullable', 'string', 'max:255', $notUrl],
            'youtube_profile' => ['nullable', 'string', 'max:255', $notUrl],
            'discord_profile' => [
                'nullable', 'string', 'max:255', $notUrl,
                Rule::unique('users', 'discord_profile')->ignore($user->id),
            ],
            'user_emoji' => ['nullable', 'string', new EmojiString(3)],
            'observer_mode' => ['nullable', 'string'],
            'team_max_map_tier' => ['nullable', 'integer', 'in:1,2'],
        ], [
            'discord_profile.unique' => 'This discord profile is already being used by another user.',
        ]);

        $oldAvatarPath = $user->avatar_path;

        DB::transaction(function () use ($request, $user)
        {
            $userSettings = $user->userSettings ?? new UserSettings();
            $userSettings->user_id = $user->id;

            foreach (self::BOOLEAN_SETTINGS as $field)
            {
                if ($request->has($field))
                {
                    $userSettings->{$field} = $request->boolean($field);
                }
            }

            if ($request->has('team_max_map_tier'))
            {
                $userSettings->team_max_map_tier = $request->filled('team_max_map_tier') ? (int) $request->input('team_max_map_tier') : null;
            }

            $userSettings->applyObserverMode($user, $request->input('observer_mode'), 'web');
            $userSettings->save();

            foreach (self::SOCIAL_FIELDS as $field)
            {
                if ($request->has($field))
                {
                    $user->{$field} = $request->input($field);
                }
            }

            if ($user->getIsAllowedToUploadAvatarOrEmoji())
            {
                // The file itself is deleted after the commit, by deleteReplaced() below.
                if ($request->boolean('removeAvatar'))
                {
                    $user->avatar_path = null;
                }

                if ($request->filled('user_emoji'))
                {
                    $user->emoji = json_encode($request->input('user_emoji'));
                }

                if ($request->boolean('remove_emoji'))
                {
                    $user->emoji = null;
                }

                if ($request->hasFile('avatar'))
                {
                    $user->avatar_path = $this->avatarService->store($request->file('avatar'), "avatars/{$user->id}");
                }
            }

            $user->save();
        });

        // Only after the commit: the old file must stay if the save failed.
        $this->avatarService->deleteReplaced($oldAvatarPath, $user->avatar_path);

        $request->session()->flash("success", 'User settings updated!');
        return redirect()->back();
    }
}
