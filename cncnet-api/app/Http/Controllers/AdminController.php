<?php

namespace App\Http\Controllers;

use App\Actions\User\AnonymizeUserAction;
use App\Helpers\GameHelper;
use App\Http\Services\AdminService;
use App\Http\Services\AvatarService;
use App\Http\Services\LadderService;
use App\Models\Clan;
use App\Models\GameObjectSchema;
use App\Models\GameReport;
use App\Models\Ladder;
use App\Models\LadderHistory;
use App\Models\LadderType;
use App\Models\Player;
use App\Models\PlayerCache;
use App\Models\PlayerGameReport;
use App\Models\SpawnOptionString;
use App\Models\URLHelper;
use App\Models\User;
use App\Models\Side;
use App\Models\Game;
use App\Models\UserPro;
use App\Models\UserSettings;
use App\Services\MatchReports\MatchReportService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Models\IpAddressHistory;
use App\Models\QmUserId;
use Spatie\Activitylog\Models\Activity;

class AdminController extends Controller
{
    /**
     * Tabs on the ladder setup page, keyed by their ?tab= value, in display order.
     */
    public const LADDER_SETUP_TABS = [
        'general'     => 'General',
        'staff'       => 'Staff',
        'factions'    => 'Factions',
        'maps'        => 'Maps',
        'matchmaking' => 'Matchmaking',
        'scoring'     => 'Scoring',
        'game-client' => 'Game & Client',
        'danger'      => 'Danger zone',
    ];

    /**
     * Show audit log events with filtering.
     */
    public function getAuditLog(Request $request)
    {
        if (!$request->user() || !$request->user()->isAdmin())
        {
            abort(403);
        }

        $query = Activity::query();

        if ($request->filled('model_type'))
        {
            $query->where('subject_type', $request->input('model_type'));
        }
        if ($request->filled('event'))
        {
            $query->where('event', $request->input('event'));
        }

        $activities = $query->with('causer')->orderByDesc('created_at')->paginate(30);

        return view('admin.audit-log', compact('activities'));
    }
    /**
     * Show all observer users and allow add/remove.
     */
    public function getObservers(Request $request)
    {
        if (!$request->user() || !$request->user()->isAdmin())
        {
            abort(403);
        }
        $observers = User::where('group', User::Observer)->get();
        return view('admin.observers', [
            'observers' => $observers
        ]);
    }

    /**
     * Add a user as observer by ID or email.
     */
    public function addObserver(Request $request)
    {
        if (!$request->user() || !$request->user()->isAdmin())
        {
            abort(403);
        }
        $request->validate([
            'user_identifier' => 'required'
        ]);
        $input = $request->input('user_identifier');
        $user = User::where('email', $input)
            ->orWhere('name', $input)
            ->first();
        if ($user)
        {
            $user->group = User::Observer;
            $user->save();
            return redirect()->route('admin.observers')->with('success', 'User added as observer.');
        }
        return redirect()->route('admin.observers')->with('error', 'User not found.');
    }

    /**
     * Remove observer status from user.
     */
    public function removeObserver(Request $request)
    {
        if (!$request->user() || !$request->user()->isAdmin())
        {
            abort(403);
        }
        $request->validate([
            'user_id' => 'required|integer|exists:users,id'
        ]);
        $user = User::find($request->input('user_id'));
        if ($user && $user->group === User::Observer)
        {
            $user->group = User::User;
            $user->save();
            return redirect()->route('admin.observers')->with('success', 'Observer removed.');
        }
        return redirect()->route('admin.observers')->with('error', 'User not found or not an observer.');
    }
    private $ladderService;
    private $adminService;

    public function __construct()
    {
        $this->ladderService = new LadderService();
        $this->adminService = new AdminService();
    }

    public function getAdminIndex(Request $request)
    {
        return view("admin.index", [
            "ladders" => $this->ladderService->getLadders(),
            "clan_ladders" => $this->ladderService->getLatestLadders(),
            "all_ladders" => \App\Models\Ladder::all(),
            "schemas" => \App\Models\GameObjectSchema::managedBy($request->user()),
            "user" => $request->user(),
        ]);
    }

    public function getWashedGames($ladderAbbreviation = null)
    {
        $ladder = Ladder::where('abbreviation', $ladderAbbreviation)->first();

        if ($ladder == null)
            abort(404);

        $ladderHistory = $ladder->currentHistory();

        $washedGames = \App\Models\GameAudit::where('game_audit.ladder_history_id', $ladderHistory->id)
            ->orderBy('game_audit.created_at', 'DESC')
            ->paginate(10);

        return view("admin.washed-games", [
            "washed_games" => $washedGames,
            "ladderHistory" => $ladderHistory
        ]);
    }

    public function getLadderSetupIndex(Request $request, $ladderId = null)
    {
        $ladder = \App\Models\Ladder::find($ladderId);

        if ($ladder === null)
            return null;

        $ladders = $this->ladderService->getLatestLadders();
        $clan_ladders = $this->ladderService->getLatestClanLadders();
        $objectSchemas = GameObjectSchema::all();
        $rule = $ladder->qmLadderRules;
        $mapPools = $ladder->mapPools;
        $maps = $ladder->maps;
        $user = $request->user();
        $spawnOptions = \App\Models\SpawnOption::with('name')->get();
        $ladderTypes = \App\Models\Ladder::LADDER_TYPES;

        // Only a whitelisted key is ever rendered; anything else falls back to General.
        $tabs = self::LADDER_SETUP_TABS;
        $requestedTab = $request->query('tab');
        $activeTab = is_string($requestedTab) && array_key_exists($requestedTab, $tabs) ? $requestedTab : 'general';

        $admins = $ladder->admins()->with('user')->get();
        $moderators = $ladder->moderators()->where('admin', '=', false)->with('user')->get();
        $testers = $ladder->testers()->where('admin', '=', false)->where('moderator', '=', false)->with('user')->get();
        $sides = $ladder->sides()->orderBy('local_id', 'ASC')->get();
        $nextSideIndex = ($sides->max('local_id') ?? -1) + 1;
        $spawnOptionValues = $ladder->spawnOptionValues()->with(['spawnOption.name', 'value'])->get();
        $alerts = $ladder->alerts;

        return view("admin.ladder-setup", compact(
            'ladders',
            'ladder',
            'clan_ladders',
            'objectSchemas',
            'rule',
            'mapPools',
            'maps',
            'user',
            'spawnOptions',
            'ladderTypes',
            'tabs',
            'activeTab',
            'admins',
            'moderators',
            'testers',
            'sides',
            'nextSideIndex',
            'spawnOptionValues',
            'alerts'
        ));
    }

    public function getGameSchemaSetup(Request $request, $gameSchemaId)
    {
        $gameSchema = GameObjectSchema::find($gameSchemaId);
        if ($gameSchema === null)
            abort(404);

        $countableGameObjects = $gameSchema->countableGameObjects;

        $heapNames = \App\Models\CountableObjectHeap::all();
        $managers = $gameSchema->managers;

        return view("admin.schema-setup", compact('gameSchema', 'countableGameObjects', 'heapNames', 'managers'));
    }

    public function saveSchemaManager(Request $request, $gameSchemaId)
    {
        $gameSchema = GameObjectSchema::find($gameSchemaId);
        if ($gameSchema === null)
            abort(404);

        $user = User::where('email', '=', $request->email)->first();

        if ($user === null)
        {
            $request->session()->flash('error', "No user with email: {$request->email}");
            return redirect()->back();
        }

        $manager = \App\Models\ObjectSchemaManager::firstOrCreate(['game_object_schema_id' => $gameSchema->id, 'user_id' => $user->id]);

        $request->session()->flash('success', "Manager added");
        return redirect()->back();
    }

    public function saveGameSchema(Request $request, $gameSchemaId)
    {
        $gameSchema = GameObjectSchema::find($gameSchemaId);
        if ($gameSchema === null)
            abort(404);

        $gameSchema->name = $request->name;
        $gameSchema->save();

        $request->session()->flash('success', "Schema has been updated");
        return redirect()->back();
    }


    public function saveGameObject(Request $request, $gameSchemaId, $objectId)
    {
        $gameSchema = GameObjectSchema::find($gameSchemaId);
        if ($gameSchema === null)
            abort(404);

        $object = \App\Models\CountableGameObject::find($objectId);

        if ($request->id == "new")
        {
            $object = new \App\Models\CountableObjectHeap;
        }
        else if ($object === null)
        {
            abort(404);
        }

        $request->session()->flash('success', "Object has been updated");
        $object->fill($request->all());
        $object->save();
        return redirect()->back();
    }

    public function postLadderSetupRules(Request $request, $ladderId)
    {
        return $this->adminService->saveQMLadderRulesRequest($request, $ladderId);
    }

    /**
     * Add, update or remove a spawn option value, either ladder-wide (no qm_map_id)
     * or for one map of this ladder's map pools (qm_map_id). Only values that belong
     * to the ladder in the URL can be changed; the ladder_id field in the request is ignored.
     */
    public function editSpawnOptionValue(Request $request, $ladderId)
    {
        $ladderId = (int) $ladderId;

        if ($request->id == "new")
            $sov = new \App\Models\SpawnOptionValue;
        else
            $sov = \App\Models\SpawnOptionValue::find($request->id);

        if ($sov !== null && $sov->exists && !$this->spawnOptionValueBelongsToLadder($sov, $ladderId))
        {
            // Treat another ladder's option as missing rather than revealing that it exists.
            $sov = null;
        }

        $isDelete = $request->update !== null && $request->update == 2;

        if ($sov === null || ($isDelete && !$sov->exists))
        {
            $request->session()->flash('error', "Option not found, it may already have been removed.");
            return redirect()->back();
        }

        if ($isDelete)
        {
            $sov->delete();
            $request->session()->flash('success', "Option has been deleted.");
        }
        else
        {
            if (!$request->filled('spawn_option_id') || !\App\Models\SpawnOption::whereKey($request->spawn_option_id)->exists())
            {
                $request->session()->flash('error', "Spawn option not found.");
                return redirect()->back();
            }

            if ($request->value === null || trim((string) $request->value) === '')
            {
                $request->session()->flash('error', "A value is required.");
                return redirect()->back();
            }

            if ($sov->exists)
            {
                // An update keeps the option's scope; a map option never becomes ladder-wide, or the reverse.
                $qmMapId = $sov->qm_map_id !== null ? (int) $sov->qm_map_id : null;
            }
            else
            {
                $qmMapId = $request->filled('qm_map_id') ? (int) $request->qm_map_id : null;
                if ($qmMapId !== null && !$this->qmMapBelongsToLadder($qmMapId, $ladderId))
                {
                    $request->session()->flash('error', "Map not found on this ladder.");
                    return redirect()->back();
                }
            }

            // Map options are tied to their map; ladder options to the ladder in the URL.
            $sov->ladder_id = $qmMapId === null ? $ladderId : null;
            $sov->qm_map_id = $qmMapId;
            $sov->spawn_option_id = $request->spawn_option_id;
            $sov->value_id = SpawnOptionString::findOrCreate($request->value)->id;
            $sov->save();
            $request->session()->flash('success', "Option has been updated.");
        }

        return redirect()->back();
    }

    private function spawnOptionValueBelongsToLadder(\App\Models\SpawnOptionValue $sov, int $ladderId): bool
    {
        if ($sov->qm_map_id !== null)
            return $this->qmMapBelongsToLadder((int) $sov->qm_map_id, $ladderId);

        return (int) $sov->ladder_id === $ladderId;
    }

    private function qmMapBelongsToLadder(int $qmMapId, int $ladderId): bool
    {
        // The map pool decides which ladder a map belongs to.
        return \App\Models\QmMap::where('qm_maps.id', '=', $qmMapId)
            ->join('map_pools', 'map_pools.id', '=', 'qm_maps.map_pool_id')
            ->where('map_pools.ladder_id', '=', $ladderId)
            ->exists();
    }

    public function getChatBannedUsers(Request $request)
    {
        if ($request->user() == null || !$request->user()->isAdmin())
            return response('Unauthorized.', 401);

        $users = User::where("chat_allowed", false)->get();

        return view("admin.chatban-users", [
            "users" => $users,
        ]);
    }

    private function buildDuplicateList(User $user, Collection $ipDuplicates, Collection $qmDuplicates)
    {
        $userId = $user->id;
        $userPrimaryId = $user->primaryId();

        $allDupes = collect();

        // Add duplicates with the same IP.
        foreach ($ipDuplicates as $dupe)
        {
            $allDupes->push([
                'user' => $dupe,
                'reason' => 'Recent IP',
            ]);
        }

        // Add duplicates based on QM-ID. If already matched by IP, combine the reasons.
        foreach ($qmDuplicates as $dupe)
        {
            $existingIndex = $allDupes->search(fn($item) => $item['user']->id === $dupe->id);
            if ($existingIndex !== false)
            {
                // Combine IP reason with QM-ID reason.
                $existingReason = $allDupes[$existingIndex]['reason'];
                if (!str_contains($existingReason, 'QM-ID'))
                {
                    $existingItem = $allDupes->get($existingIndex);
                    $existingReason = $existingItem['reason'];

                    if (!str_contains($existingReason, 'QM-ID'))
                    {
                        $updatedItem = $existingItem;
                        $updatedItem['reason'] = $existingReason . ' & QM-ID';
                        $allDupes->put($existingIndex, $updatedItem);
                    }
                }
            }
            else
            {
                $allDupes->push(['user' => $dupe, 'reason' => 'QM-ID']);
            }
        }

        // Find related users, which are not connected by IP & QM-ID. These are considered
        // duplicates by manual action.
        foreach ($user->collectDuplicates() as $relatedUser)
        {
            $existingIndex = $allDupes->search(fn($item) => $item['user']->id === $relatedUser->id);
            if ($existingIndex === false)
            {
                $allDupes->push([
                    'user' => $relatedUser,
                    'reason' => 'Indirect or marked manually',
                ]);
            }
        }

        // Final grouping in confirmed/unconfirmed/rejected.
        $confirmed = collect();
        $unconfirmed = collect();
        $rejected = collect();

        foreach ($allDupes->unique('user.id') as $entry)
        {
            $dupeUser = $entry['user'];
            $reason = $entry['reason'];

            if (!str_contains($reason, 'IP'))
            {
                // Perform a full IP history comparison if 'IP' is not already part of the reason.
                // This helps preserve the IP-based link even if users no longer share a current IP.
                // Only accept IP-matches within a 1.5 year range.
                $userIpMap = IpAddressHistory::where('user_id', $user->id)->get()->groupBy('ip_address_id');
                $dupeIpMap = IpAddressHistory::where('user_id', $dupeUser->id)->get()->groupBy('ip_address_id');

                $commonIpIds = array_intersect($userIpMap->keys()->all(), $dupeIpMap->keys()->all());
                $matched = false;

                foreach ($commonIpIds as $ipId)
                {
                    foreach ($userIpMap[$ipId] as $uEntry)
                    {
                        foreach ($dupeIpMap[$ipId] as $dEntry)
                        {
                            $diffInDays = abs($uEntry->created_at->diffInDays($dEntry->created_at));
                            if ($diffInDays <= 500)
                            {
                                $matched = true;
                                break 3;
                            }
                        }
                    }
                }

                if ($matched && str_contains($reason, "manually"))
                {
                    $reason = 'IP';
                }
                else if ($matched)
                {
                    $reason .= ' & IP';
                }
            }

            if ($userPrimaryId === $dupeUser->primaryId())
            {
                $confirmed->push([
                    'user' => $dupeUser,
                    'reason' => $reason,
                ]);
            }
            elseif ($user->isDuplicate() && $dupeUser->isConfirmedPrimary() && $userPrimaryId !== $dupeUser->primaryId())
            {
                // Duplicate is primary, user is duplicate, but they are not related.
                $rejected->push([
                    'user' => $dupeUser,
                    'reason' => $reason . ', but different primary account',
                ]);
            }
            elseif ($user->isConfirmedPrimary() && $dupeUser->isConfirmedPrimary())
            {
                // Both accounts are confirmed primary. This connection is considered rejected.
                $rejected->push([
                    'user' => $dupeUser,
                    'reason' => $reason . ', but both are confirmed primary accounts',
                ]);
            }
            elseif ($dupeUser->isDuplicate() && !$user->isUnconfirmedPrimary())
            {
                $rejected->push([
                    'user' => $dupeUser,
                    'reason' => $reason . ', but user is already a duplicate of #' . $dupeUser->primary_user_id,
                ]);
            }
            elseif ($dupeUser->primary_user_id === null)
            {
                $unconfirmed->push([
                    'user' => $dupeUser,
                    'reason' => $reason,
                ]);
            }
        }

        return [
            'confirmed'   => $confirmed,
            'unconfirmed' => $unconfirmed,
            'rejected'    => $rejected,
        ];
    }

    private function loadDuplicateDataForUser(User $user): array
    {
        $ipAddressId = $user->ip_address_id;
        $qmIds = \App\Models\QmUserId::where('user_id', $user->id)
            ->pluck('qm_user_id')
            ->unique();

        $ipDuplicates = collect();
        if ($ipAddressId)
        {
            $ipDuplicates = \App\Models\IpAddressHistory::with('user')
                ->where('ip_address_id', $ipAddressId)
                ->where('user_id', '!=', $user->id)
                ->get()
                ->pluck('user')
                ->filter()
                ->unique('id')
                ->values();
        }

        $qmDuplicates = collect();
        if ($qmIds->isNotEmpty())
        {
            $qmDuplicates = \App\Models\QmUserId::with('user')
                ->whereIn('qm_user_id', $qmIds)
                ->where('user_id', '!=', $user->id)
                ->get()
                ->pluck('user')
                ->filter()
                ->unique('id')
                ->values();
        }

        return $this->buildDuplicateList(
            $user,
            $ipDuplicates,
            $qmDuplicates
        );
    }

    private function loadDuplicateDataForUsers(Collection $users): array
    {
        $result = [];

        foreach ($users as $user)
        {
            $result[$user->id] = $this->loadDuplicateDataForUser($user);
        }

        return $result;
    }

    public function getManageUsersIndex(Request $request)
    {
        $hostname = $request->hostname;
        $userIdOrAlias = $request->userIdOrAlias ?: $request->input('userId');
        $search = $request->search;

        if (!$request->user() || !$request->user()->isAdmin())
        {
            return response('Unauthorized.', 401);
        }

        $users = collect();

        if ($search)
        {
            $players = Cache::remember(
                "admin/users/players/{$search}",
                20 * 60,
                fn() =>
                Player::where('username', '=', $search)->get()
            );

            $playerUsers = $players->map(fn($p) => $p->user)->filter();
            $users = $users->concat($playerUsers);
        }

        if ($userIdOrAlias)
        {
            $queryUsers = Cache::remember("admin/users/users/{$userIdOrAlias}", 20 * 60, function () use ($userIdOrAlias)
            {
                return User::where(function ($query) use ($userIdOrAlias)
                {
                    if (is_numeric($userIdOrAlias))
                    {
                        $query->orWhere('id', $userIdOrAlias);
                    }
                    $query->orWhere('alias', 'like', '%' . $userIdOrAlias . '%');
                })->get();
            });

            $users = $users->concat($queryUsers);
        }

        // Remove nulls and duplicates
        $users = $users->filter()->unique('id')->take(10)->values(); // limit to 10 users maximum

        $userIds = $users->pluck('id');
        $ipAddressIds = $users->pluck('ip_address_id')->filter()->unique();

        $now = Carbon::now();
        $start = $now->startOfMonth()->toDateTimeString();
        $end = $now->endOfMonth()->toDateTimeString();

        $playerNicknames = Player::with('ladder')
            ->whereIn('user_id', $userIds)
            ->get()
            ->groupBy('user_id');

        $ladderHistory = LadderHistory::where('starts', $start)
            ->where('ends', $end)
            ->first();

        $ipHistories = IpAddressHistory::with('ipaddress')
            ->whereIn('user_id', $userIds)
            ->orderBy('created_at', 'desc')  // Most recent first
            ->get()
            ->groupBy('user_id');

        $qmUserIds = QmUserId::with('user')
            ->whereIn('user_id', $userIds)
            ->get()
            ->groupBy('user_id');

        // Map ip_address_id → user_id for reverse lookup
        $userIpMap = $users->mapWithKeys(fn($u) => [$u->ip_address_id => $u->id]);

        // Now collect all primary users.
        $primaryUserIds = $users
            ->pluck('primary_user_id')
            ->filter()
            ->unique()
            ->values();

        $primaryUsers = User::whereIn('id', $primaryUserIds)->get()->keyBy('id');

        return view("admin.manage-users", [
            "users" => $users,
            "search" => $search,
            "userId" => null,
            "hostname" => $hostname,
            "alias" => null,
            "userIdOrAlias" => $userIdOrAlias,
            "playerNicknames" => $playerNicknames,
            "ladderHistory" => $ladderHistory,
            "ipHistories" => $ipHistories,
            "qmUserIds" => $qmUserIds,
            "primaryUsers" => $primaryUsers,
            "duplicatesByUser" => $this->loadDuplicateDataForUsers($users)
        ]);
    }

    public function saveProList(Request $request)
    {
        try
        {
            $ladder = Ladder::findOrFail($request->ladderId);
            UserPro::where("ladder_id", $ladder->id)->delete();

            if ($request->userProIds)
            {
                foreach ($request->userProIds as $userId)
                {
                    $userPro = new UserPro();
                    $userPro->user_id = $userId;
                    $userPro->ladder_id = $ladder->id;
                    $userPro->save();
                }
            }

            $request->session()->flash('success', "List saved");
            return redirect()->back();
        }
        catch (Exception $ex)
        {
            report($ex);
        }
    }

    public function getManageClansIndex(Request $request)
    {
        if ($request->user() == null || !$request->user()->isAdmin())
            return response('Unauthorized.', 401);

        $ladder = Ladder::where("abbreviation", "ra2-cl")->first();
        $ladderHistory = $ladder->currentHistory();

        if ($request->search)
        {
            $clans = Clan::where("short", "like", "%" . $request->search . "%")->paginate(50);
        }
        else
        {
            $clans = Clan::orderBy("short")->paginate(50);
        }

        return view("admin.manage-clans", [
            "clans" => $clans,
            "ladder" => $ladder,
            "history" => $ladderHistory,
            "search" => $request->search
        ]);
    }

    public function updateClan(Request $request)
    {
        if ($request->user() == null || !$request->user()->isAdmin())
            return response('Unauthorized.', 401);

        $clan = Clan::find($request->clan_id);
        $clan->fill($request->all());
        $clan->save();

        $request->session()->flash("success", 'Clan updated');
        return redirect()->back();
    }

    public function getEditUser(Request $request)
    {
        $user = User::findOrFail($request->userId);
        $duplicates = $this->loadDuplicateDataForUser($user);

        return view("admin.edit-user", [
            "user" => $user,
            "duplicates" => $duplicates,
            "anonymizeGroup" => $user->collectDuplicates(true),
        ]);
    }

    /**
     * Anonymizes the user and every duplicate account linked to them right away.
     */
    public function anonymizeUser(Request $request, AnonymizeUserAction $action)
    {
        $target = User::findOrFail($request->userId);
        $group = $target->collectDuplicates(true);
        $editPage = redirect()->route('admin.edit-user', ['userId' => $target->id]);

        if ($group->every(fn (User $u) => $u->isAnonymized()))
        {
            return $editPage->with('info', 'Account is already anonymized');
        }

        if ($group->contains(fn (User $u) => $u->isModerator()) || $group->contains('id', $request->user()->id))
        {
            return redirect()->back()->with('error', 'Staff accounts and your own account cannot be anonymized.');
        }

        $typed = $request->input('confirm_name');
        if (!is_string($typed) || trim($typed) === '' || trim($typed) !== trim($target->name))
        {
            return redirect()->back()->with('error', "The name you typed does not match {$target->name}. Nothing was changed.");
        }

        $result = $action->execute($target);

        if ($result->count() === 0)
        {
            return $editPage->with('info', 'Account is already anonymized');
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($target)
            ->event('anonymized')
            ->withProperties(['user_ids' => $result->userIds])
            ->log('Account anonymized');

        return $editPage->with('success', "Anonymized {$result->count()} account(s).");
    }

    public function updateUser(Request $request, AvatarService $avatarService)
    {
        $user = User::where("id", $request->userId)->first();

        if ($request->removeUserAvatar == "on")
        {
            $oldAvatarPath = $user->avatar_path;
            $user->avatar_path = null;
            $user->save();
            // Only after the save: the file must stay if it failed.
            $avatarService->deleteReplaced($oldAvatarPath, null);
        }

        if ($request->removeUserEmoji == "on")
        {
            $user->emoji = null;
            $user->save();
        }

        if ($request->restrictAvatarUpload == "on")
        {
            $user->restrictAvatarUpload(true);
        }
        else
        {
            $user->restrictAvatarUpload(false);
        }

        if ($request->userAllowedToChat == "on")
        {
            $user->chat_allowed = true;
            $user->save();
        }
        else
        {
            $user->chat_allowed = false;
            $user->save();
        }

        if ($request->can_observe == "on" && !$user->isModerator())
        {
            $user->group = 'Observer';
            $user->save();
        }
        else if ($request->can_observe != "on" && !$user->isModerator())
        {
            $user->group = 'User';
            $user->save();
        }

        if ($request->exists('alias') && trim($request->alias) !== ($user->alias ?? ''))
        {
            if ($user->isDuplicate())
            {
                return back()->withFragment("settings")->withErrors(['alias' => 'Cannot assign alias. This user is a duplicate of #' . $user->primary_user_id . '.'])->withInput();
            }

            $request->validate(
                [
                    'alias' => [
                        'nullable',
                        'string',
                        'min:2',
                        'max:20',
                        'regex:/^[A-Z][a-zA-Z]{1,19}$/',
                        'unique:users,alias,' . $user->id,
                    ]
                ],
                [
                    'alias.regex' => 'The alias must start with an uppercase letter and contain only letters.',
                    'alias.unique' => 'This alias is already taken.',
                    'alias.min' => 'Minimum length for alias is 2.',
                    'alias.max' => 'Maximum length for alias is 20.'
                ]
            );

            if (preg_match('/[A-Z]{2}/', $request->alias))
            {
                return back()->withFragment("settings")->withErrors(['alias' => 'No consecutive uppercase letters allowed in alias.'])->withInput();
            }

            $user->updateAlias($request->alias);
        }

        $user->userSettings->is_anonymous = $request->is_anonymous == "on" ? true : false;
        $user->userSettings->unrestricted_2v2 = $request->unrestricted_2v2 == "on" ? true : false;
        $user->userSettings->save();

        $duplicates = $this->loadDuplicateDataForUser($user);

        return view("admin.edit-user", [
            "user" => $user,
            "duplicates" => $duplicates,
            "anonymizeGroup" => $user->collectDuplicates(true),
        ]);
    }

    public function confirmDuplicate(Request $request)
    {
        // Two users are passed to this function which need to be linked together. We don't know which one is the primary user and
        // which one is the duplicate. Since a user account can have three states (confirmed primary, unconfirmed primrary, duplicate), we
        // have to handle all 9 cases.

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'duplicate_user_id' => 'required|integer',
        ]);


        $user = User::findOrFail($validated['user_id']);
        $dupe = User::find($validated['duplicate_user_id']);

        if (!$dupe)
        {
            return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "The given user #{$validated['duplicate_user_id']} does not exist."])->withInput();
        }

        if ($user->isConfirmedPrimary())
        {
            if ($dupe->isUnconfirmedPrimary())
            {
                $dupe->primary_user_id = $user->id;
                $dupe->clearCacheAndSave();
                if ($user->primary_user_id === null)
                {
                    $user->primary_user_id = $user->id;
                    $user->clearCacheAndSave();
                }
                return back()->withFragment("duplicate_handling")->with('status', "Confirmed (#{$dupe->id}) as a duplicate of (#{$user->id}).");
            }
            else if ($dupe->isConfirmedPrimary())
            {
                return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "Unable to confirm #{$dupe->id} as a duplicate of #{$user->id}, because both are primary accounts."])->withInput();
            }
            else
            {
                // This is already a duplicate.
                return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "No action taken. #{$dupe->id} is already a duplicate of #{$dupe->primary_user_id}."])->withInput();
            }
        }
        else if ($user->isUnconfirmedPrimary())
        {
            if ($dupe->isUnconfirmedPrimary())
            {
                // Need to make user a primary account in order to assign duplicates.
                $dupe->primary_user_id = $user->id;
                $dupe->clearCacheAndSave();
                $user->primary_user_id = $user->id;
                $user->clearCacheAndSave();
                return back()->withFragment("duplicate_handling")->with('status', "Confirmed (#{$dupe->id}) as a duplicate of (#{$user->id}).");
            }
            else if ($dupe->isConfirmedPrimary())
            {
                // Ok, so user is the dupe and dupe is a primary account.
                $user->primary_user_id = $dupe->id;
                $user->clearCacheAndSave();
                $dupe->primary_user_id = $dupe->id;
                $dupe->clearCacheAndSave();
                return back()->withFragment("duplicate_handling")->with('status', "Confirmed (#{$user->id}) as a duplicate of (#{$dupe->id}).");
            }
            else
            {
                // User needs to be linked to duplicates primary account.
                $user->primary_user_id = $dupe->primary_user_id;
                $user->clearCacheAndSave();
                return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "No action taken. #{$dupe->id} is already a duplicate of #{$dupe->primary_user_id}."])->withInput();
            }
        }
        else if ($user->isDuplicate())
        {
            if ($dupe->isUnconfirmedPrimary())
            {
                $dupe->primary_user_id = $user->primary_user_id;
                $dupe->clearCacheAndSave();
                return back()->withFragment("duplicate_handling")->with('status', "Confirmed (#{$dupe->id}) as a duplicate of (#{$user->primary_user_id}).");
            }
            else if ($dupe->isDuplicate())
            {
                return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "No action taken. #{$dupe->id} is already a duplicate of #{$dupe->primary_user_id}."])->withInput();
            }
            else if ($dupe->isConfirmedPrimary())
            {
                return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "No action taken. #{$dupe->id} is a primary account."])->withInput();
            }
        }

        // This is not supposed to happen.
        return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "Unable to confirm #{$dupe->id} as a duplicate of #{$user->id} for unknown reason."])->withInput();
    }

    public function resetToUnconfirmedPrimary(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id'
        ]);

        $user = User::find($validated['user_id']);
        $dups = User::where('primary_user_id', $user->id)->where('id', '!=', $user->id)->get();

        if ($dups->count() > 0)
        {
            return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "This user has linked duplicates. Cannot convert to unconfirmed primary."]);
        }
        else if (!empty($user->alias))
        {
            return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "This user has an alias. Cannot convert to unconfirmed primary."]);
        }

        $user->primary_user_id = null;
        $user->clearCacheAndSave();
        return back()->withFragment("duplicate_handling")->with('status', "Account is now unconfirmed primary.");
    }

    public function unlinkDuplicate(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'duplicate_user_id' => 'required|integer|exists:users,id'
        ]);

        $user = User::findOrFail($validated['user_id']);
        $dupe = User::findOrFail($validated['duplicate_user_id']);

        // Helper closure to reset primary_user_id for primary accounts that no longer have duplicates.
        // An account is marked as primary by setting its own id as primary_user_id when the first duplicate is linked.
        // If the last duplicate is unlinked, primary_user_id should be reset to null.
        $maybeClearPrimaryFlag = function (User $primary)
        {
            $hasDuplicates = User::where('primary_user_id', $primary->id)->where('id', '!=', $primary->id)->exists();
            if (!$hasDuplicates && $primary->primary_user_id === $primary->id)
            {
                $primary->primary_user_id = null;
                $primary->clearCacheAndSave();
            }
        };

        // Case 1: User is the primary.
        if ($dupe->primary_user_id === $user->id)
        {
            $dupe->primary_user_id = null;
            $dupe->clearCacheAndSave();
            $maybeClearPrimaryFlag($user);
            return back()->withFragment("duplicate_handling")->with('status', "Duplicate (#{$dupe->id}) unlinked from primary (#{$user->id}).");
        }

        // Case 2: The duplicate is the primary.
        if ($user->primary_user_id === $dupe->id)
        {
            $user->primary_user_id = null;
            $user->clearCacheAndSave();
            $maybeClearPrimaryFlag($dupe);
            return back()->withFragment("duplicate_handling")->with('status', "Duplicate (#{$user->id}) unlinked from primary (#{$dupe->id}).");
        }

        // Case 3: User and dupe have the same primary.
        if ($user->primary_user_id === $dupe->primary_user_id && $user->primary_user_id != null && $user->id != $dupe->id)
        {
            $primary = User::find($user->primary_user_id);
            $text = "Duplicate (#{$user->id}) unlinked from primary (#{$user->primary_user_id}).";
            $user->primary_user_id = null;
            $user->clearCacheAndSave();
            $maybeClearPrimaryFlag($primary);
            return back()->withFragment("duplicate_handling")->with('status', $text);
        }

        // This is not supposed to happen.
        return back()->withFragment("duplicate_handling")->withErrors(["duplicate_action" => "Invalid unlink attempt (User {$user->id}, Dupe {$dupe->id})"])->withInput();
    }

    public function getManageGameIndex(Request $request, $cncnetGame = null)
    {
        $ladder = \App\Models\Ladder::where("abbreviation", "=", $cncnetGame)->first();

        if ($ladder == null)
            return "No ladder";

        $date = Carbon::now();
        $start = $date->startOfMonth()->toDateTimeString();
        $end = $date->endOfMonth()->toDateTimeString();

        $history = \App\Models\LadderHistory::where("starts", "=", $start)
            ->where("ends", "=", $end)
            ->where("ladder_id", "=", $ladder->id)
            ->first();

        $games = Game::where("ladder_history_id", "=", $history->id)->orderBy("id", "DESC")->limit(100);
        return view("admin.manage-games", ["games" => $games, "ladder" => $ladder, "history" => $history]);
    }

    public function deleteGame(Request $request)
    {
        $game = Game::find($request->game_id);
        if ($game == null) return "Game not found";

        // Just remove the game_report_id linkage rather than actually delete anything
        $game->game_report_id = null;
        $game->save;

        $request->session()->flash('success', "Game has been deleted");
        return redirect()->back();
    }

    public function switchGameReport(Request $request)
    {
        $game = \App\Models\Game::find($request->game_id);
        if ($game === null) return "Game not found";

        $gameReport = $game->allReports()->find($request->game_report_id);
        if ($gameReport === null) return "Game Report not found";

        $currentReport = $game->report()->first();
        if ($currentReport !== null)
        {
            $currentReport->best_report = false;
            $currentReport->save();
        }

        $game->game_report_id = $request->game_report_id;
        $game->save();

        $gameReport->best_report = true;
        $gameReport->save();

        $this->ladderService->undoCache($currentReport);
        $this->ladderService->updateCache($gameReport);

        // A washed result has no player rows. A failure here must not stop the wash.
        try
        {
            if ($currentReport?->playerGameReports()->exists() && !$gameReport->playerGameReports()->exists())
            {
                app(MatchReportService::class)->recordWash($game);
            }
        }
        catch (\Throwable $e)
        {
            \Log::error('Could not queue the wash note for a match report', ['game_id' => $game->id, 'exception' => get_class($e)]);
        }

        return redirect()->back();
    }

    public function washGame(Request $request)
    {
        $this->adminService->doWashGame($request->game_id, $request->user()->name);
        return redirect()->back();
    }

    public function reprocessGamePoints(Request $request)
    {
        $winningTeam = $request->input('winning_team', null);

        \Log::info("AdminController.reprocessGamePoints called", [
            'game_id' => $request->game_id,
            'winning_team_input' => $winningTeam,
            'ladder_id' => $request->route('ladderId')
        ]);

        // Validate game exists
        $game = \App\Models\Game::find($request->game_id);
        if (!$game) {
            return redirect()->back()->withErrors(['game_id' => 'Game not found']);
        }

        // Validate winning_team if provided
        if ($winningTeam !== null && $winningTeam !== '') {
            $gameReport = $game->report()->first();
            if (!$gameReport) {
                return redirect()->back()->withErrors(['game' => 'Game report not found']);
            }

            // Get non-spectator players
            $playerGameReports = $gameReport->playerGameReports()->where('spectator', 0)->get();

            if (str_starts_with($winningTeam, 'player_')) {
                // Validate player exists in this game
                $playerId = (int) str_replace('player_', '', $winningTeam);
                $playerExists = $playerGameReports->contains('player_id', $playerId);

                if (!$playerExists) {
                    return redirect()->back()->withErrors(['winning_team' => 'Selected player not found in this game']);
                }
            } else {
                // Validate team exists in this game
                $teamExists = $playerGameReports->contains('team', $winningTeam);

                if (!$teamExists) {
                    return redirect()->back()->withErrors(['winning_team' => 'Selected team not found in this game']);
                }
            }
        }

        $status = $this->adminService->reprocessGamePoints(
            $request->game_id,
            $request->user()->name,
            $winningTeam,
            $request->user()
        );

        // Build success message
        if ($winningTeam && str_starts_with($winningTeam, 'player_'))
        {
            $playerId = (int) str_replace('player_', '', $winningTeam);
            $player = \App\Models\Player::find($playerId);
            $playerName = $player ? $player->username : "Player #$playerId";
            $message = "Game points reprocessed with $playerName set as winner (status: $status)";
        }
        else if ($winningTeam)
        {
            $message = "Game points reprocessed with Team $winningTeam set as winner (status: $status)";
        }
        else
        {
            $message = "Game points reprocessed (status: $status)";
        }

        \Log::info("Reprocess complete", ['message' => $message, 'status' => $status]);

        $request->session()->flash('success', $message);
        return redirect()->back();
    }

    public function remSide(Request $request, $ladderId = null)
    {
        $ladder = Ladder::find($ladderId);

        if ($ladder === null || $ladderId === null)
        {
            $request->session()->flash('error', "Ladder not found");
            return redirect()->back();
        }

        $side = $ladder->sides()->where('local_id', '=', $request->local_id)->first();
        if ($side === null)
        {
            $request->session()->flash('error', 'Side not found');
            return redirect()->back();
        }
        $side->delete();

        $request->session()->flash('success', 'Side deleted');
        return redirect()->back();
    }

    public function addSide(Request $request, $ladderId = null)
    {
        $ladder = Ladder::find($ladderId);

        if ($ladder === null || $ladderId === null)
        {
            $request->session()->flash('error', "Ladder not found");
            return redirect()->back();
        }

        $side = $ladder->sides()->where('local_id', '=', $request->local_id)->first();
        if ($side === null)
        {
            $side = new Side;
            $side->ladder_id = $ladder->id;
            $side->local_id = $request->local_id;
        }
        $side->name = $request->name;
        $side->save();
        $request->session()->flash('success', "Side has been added or updated");

        return redirect()->back();
    }


    public function addAdmin(Request $request, $ladderId = null)
    {
        if ($ladderId === null)
        {
            $request->session()->flash('error', "No ladder specified");
        }

        $user = \App\Models\User::where('email', '=', $request->email)->first();
        if ($request->email === null || $user == null)
        {
            $request->session()->flash('error', "Unable to add the user as admin");
            return redirect()->back();
        }

        $ladderAdmin = \App\Models\LadderAdmin::findOrCreate($user->id, $ladderId);

        $ladderAdmin->admin = true;
        $ladderAdmin->moderator = true;
        $ladderAdmin->tester = true;
        $ladderAdmin->save();

        $request->session()->flash('success', "The user {$user->email} has been made promoted to admin");
        return redirect()->back();
    }

    public function removeAdmin(Request $request, $ladderId = null)
    {
        if ($ladderId === null)
        {
            $request->session()->flash('error', "No ladder specified");
        }

        if ($request->ladder_admin_id === null)
        {
            $request->session()->flash('error', "Unable to remove the user");
            return redirect()->back();
        }

        $ladderAdmin = \App\Models\LadderAdmin::find($request->ladder_admin_id);
        if ($ladderAdmin === null)
        {
            $request->session()->flash('error', "Unable to find the requested admin");
            return redirect()->back();
        }

        $ladderAdmin->admin = false;
        $ladderAdmin->moderator = false;
        $ladderAdmin->tester = false;
        $ladderAdmin->save();

        $request->session()->flash('success', "The admin {$ladderAdmin->user->email} has been removed");
        return redirect()->back();
    }

    public function addModerator(Request $request, $ladderId = null)
    {
        if ($ladderId === null)
        {
            $request->session()->flash('error', "No ladder specified");
        }

        $user = \App\Models\User::where('email', '=', $request->email)->first();
        if ($request->email === null || $user == null)
        {
            $request->session()->flash('error', "Unable to add the user as moderator");
            return redirect()->back();
        }

        $ladderAdmin = \App\Models\LadderAdmin::findOrCreate($user->id, $ladderId);

        $ladderAdmin->admin = false;
        $ladderAdmin->moderator = true;
        $ladderAdmin->tester = true;
        $ladderAdmin->save();

        $request->session()->flash('success', "The user {$user->email} has been made promoted to moderator");
        return redirect()->back();
    }

    public function removeModerator(Request $request, $ladderId = null)
    {
        if ($ladderId === null)
        {
            $request->session()->flash('error', "No ladder specified");
        }

        if ($request->ladder_admin_id === null)
        {
            $request->session()->flash('error', "Unable to remove the user");
            return redirect()->back();
        }

        $ladderAdmin = \App\Models\LadderAdmin::find($request->ladder_admin_id);
        if ($ladderAdmin === null)
        {
            $request->session()->flash('error', "Unable to find the requested moderator");
            return redirect()->back();
        }

        $ladderAdmin->admin = false;
        $ladderAdmin->moderator = false;
        $ladderAdmin->tester = false;
        $ladderAdmin->save();

        $request->session()->flash('success', "The moderator {$ladderAdmin->user->email} has been removed");
        return redirect()->back();
    }

    public function addTester(Request $request, $ladderId = null)
    {
        if ($ladderId === null)
        {
            $request->session()->flash('error', "No ladder specified");
        }

        $user = \App\Models\User::where('email', '=', $request->email)->first();
        if ($request->email === null || $user == null)
        {
            $request->session()->flash('error', "Unable to add the user as tester");
            return redirect()->back();
        }

        $ladderAdmin = \App\Models\LadderAdmin::findOrCreate($user->id, $ladderId);

        $ladderAdmin->admin = false;
        $ladderAdmin->moderator = false;
        $ladderAdmin->tester = true;
        $ladderAdmin->save();

        $request->session()->flash('success', "The user {$user->email} has been made promoted to tester");
        return redirect()->back();
    }

    public function removeTester(Request $request, $ladderId = null)
    {
        if ($ladderId === null)
        {
            $request->session()->flash('error', "No ladder specified");
        }

        if ($request->ladder_admin_id === null)
        {
            $request->session()->flash('error', "Unable to remove the user");
            return redirect()->back();
        }

        $ladderAdmin = \App\Models\LadderAdmin::find($request->ladder_admin_id);
        if ($ladderAdmin === null)
        {
            $request->session()->flash('error', "Unable to find the requested tester");
            return redirect()->back();
        }

        $ladderAdmin->admin = false;
        $ladderAdmin->moderator = false;
        $ladderAdmin->tester = false;
        $ladderAdmin->save();

        $request->session()->flash('success', "The tester {$ladderAdmin->user->email} has been removed");
        return redirect()->back();
    }

    public function getLadderPlayer(Request $request, $ladderId = null, $playerId = null)
    {
        $mod = $request->user();
        if ($playerId === null)
            return;

        $player = Player::find($playerId);

        if ($player === null || !$mod->isLadderMod($player->ladder))
            return;

        $user = $player->user;

        $ladderService = new LadderService;
        $history = $ladderService->getActiveLadderByDate(Carbon::now()->format('m-Y'), $player->ladder->abbreviation);

        $bans = $user->collectBans()->sortByDesc('created_at');

        return view(
            "admin.moderate-player",
            [
                "mod"    => $mod,
                "player" => $player,
                "user"   => $user,
                "bans"   => $bans,
                "ladder" => $player->ladder,
                "history" => $history
            ]
        );
    }

    public function getUserBan(Request $request, $ladderId = null, $playerId = null, $banType = 0)
    {
        $mod = $request->user();
        if ($playerId === null)
            return;

        $player = \App\Models\Player::find($playerId);

        if ($player === null || !$mod->isLadderMod($player->ladder))
            return;

        $user = $player->user;

        $startBan = ($banType >= \App\Models\Ban::START_NOW_BEGIN
           && $banType <= \App\Models\Ban::START_NOW_END);

        return view(
            "admin.edit-ban",
            [
                "mod"    => $mod,
                "player" => $player,
                "user"   => $user,
                "ladder" => $player->ladder,
                "id" => null,
                "expires" => null,
                "admin_id" => $mod->id,
                "user_id" => $user->id,
                "start_ban" => $startBan,
                "end_ban" => false,
                "ban_type" => $banType,
                "internal_note" => "",
                "plubic_reason" => "",
                "ip_address_id" => $user->ip->id,
                "banDesc" => \App\Models\Ban::typeToDescription($banType) . " - " . \App\Models\Ban::banStyle($banType)
            ]
        );
    }

    public function editUserBan(Request $request, $ladderId = null, $playerId = null, $banId = null)
    {
        $mod = $request->user();
        if ($playerId === null)
            return;

        $player = \App\Models\Player::find($playerId);

        if ($player === null || !$mod->isLadderMod($player->ladder))
            return;

        $ban = \App\Models\Ban::find($banId);
        if ($player === null)
            return;

        $user = $player->user;

        $expires = $ban->started() ? $ban->expires : null;

        return view(
            "admin.edit-ban",
            [
                "mod"    => $mod,
                "player" => $player,
                "user"   => $user,
                "ladder" => $player->ladder,
                "id" => $ban->id,
                "expires" => $expires,
                "admin_id" => $mod->id,
                "user_id" => $user->id,
                "ban_type" => $ban->ban_type,
                "internal_note" => $ban->internal_note,
                "plubic_reason" => $ban->plubic_reason,
                "ip_address_id" => $ban->ip_address_id,
                "start_ban" => $request->start_ban,
                "banDesc" => \App\Models\Ban::typeToDescription($ban->ban_type) . " - " . \App\Models\Ban::banStyle($ban->ban_type)
            ]
        );
    }

    public function saveUserBan(Request $request, $ladderId = null, $playerId = null, $banId = null)
    {
        $mod = $request->user();

        if ($playerId === null)
            return;

        $player = \App\Models\Player::find($playerId);

        if ($player === null || !$mod->isLadderMod($player->ladder))
            return;

        $ban = \App\Models\Ban::find($banId);
        if ($ban === null)
        {
            $ban = new \App\Models\Ban;
        }

        foreach ($ban->fillable as $col)
        {
            if ($request->has($col))
            {
                $ban[$col] = $request[$col];
            }
        }

        $ban->save();

        $banFlash = \App\Models\Ban::banStyle($request->ban_type);

        if ($request->end_ban && $request->boolean('end_ban') === true) // end the ban
        {
            $ban->expires = Carbon::now();
            $banFlash = "has ended.";
        }
        else if ($request->start_ban && $request->boolean('start_ban') === true)
        {
            $ban->checkStartBan(true); // start new ban
        }
        else
        {
            $banFlash = "reason updated"; // ban wasn't started or ended, the reason got updated
        }

        $ban->save();

        $request->session()->flash('success', "Ban " . $banFlash);
        return redirect()->action([AdminController::class, 'getLadderPlayer'], ['ladderId' => $ladderId, 'playerId' => $playerId]);
    }

    public function editLadderAlert(Request $request, $ladderId)
    {
        $this->validate($request, [
            'message'   => 'string|required',
            'expires_at' => 'required'
        ]);

        $ladder = \App\Models\Ladder::find($ladderId);

        $alert = \App\Models\LadderAlert::find($request->id);

        if ($request->submit == "delete")
        {
            $alert->delete();
            $request->session()->flash('success', "Alert has been deleted");
            return redirect()->back();
        }

        if ($request->id == 'new' || $request->id === null)
        {
            $alert = new \App\Models\LadderAlert;
            $alert->ladder_id = $ladder->id;
        }

        if ($alert === null)
        {
            $request->session()->flash('error', "No alert found with id " . $request->id);
            return redirect()->back();
        }

        $alert->message = $request->message;
        $alert->expires_at = $request->expires_at;
        $alert->save();

        $request->session()->flash('success', "Alert has been updated");
        return redirect()->back();
    }

    public function editPlayerAlert(Request $request, $ladderId, $playerId)
    {
        $player = \App\Models\Player::find($playerId);

        $alert = \App\Models\PlayerAlert::find($request->id);
        if ($request->submit == "delete")
        {
            $alert->delete();
            $request->session()->flash('success', "Alert has been deleted");
            return redirect()->back();
        }

        if ($request->id == 'new' || $request->id === null)
        {
            $alert = new \App\Models\PlayerAlert;
            $alert->player_id = $player->id;
        }

        $alert->message = $request->message;
        $alert->expires_at = $request->expires_at;
        $alert->save();

        $request->session()->flash('success', "Alert has been updated");
        return redirect()->back();
    }

    /**
     * Set all player's points for their played games to 0 of a given ladder history.
     */
    public function laundryService(Request $request)
    {
        $ladderHistoryId = $request->ladderHistory_id;

        $playerId = $request->player_id;

        $ladderHistory = \App\Models\LadderHistory::find($ladderHistoryId);

        if ($ladderHistory == null)
            $request->session()->flash('error', 'Unabled to find ladder history');

        $playerCache = \App\Models\PlayerCache::where('player_id', '=', $playerId)
            ->where('ladder_history_id', '=', $ladderHistoryId)
            ->first();
        if ($playerCache == null)
            $request->session()->flash('error', 'Unabled to find player cache');

        //Query for the player's game reports from the ladder history month
        $playerGameReports = \App\Models\PlayerGameReport::where('player_id', '=', $playerId)->where('created_at', '<', $ladderHistory->ends)->where('created_at', '>', $ladderHistory->starts)->get();

        //set the players points to 0
        foreach ($playerGameReports as $playerGameReport)
        {
            if ($playerGameReport->points != 0)
            {
                $playerGameReport->backupPts = $playerGameReport->points;
                $playerGameReport->points = 0;
                $playerGameReport->save();
            }
        }

        $playerCache->points = 0;
        $playerCache->save();

        $request->session()->flash('success', "Player games have been laundered");
        return redirect()->back();
    }

    /**
     * Reverse Launder and restore a player's points from their games.
     */
    public function undoLaundryService(Request $request)
    {
        $ladderHistoryId = $request->ladderHistory_id;

        $playerId = $request->player_id;

        $ladderHistory = \App\Models\LadderHistory::find($ladderHistoryId);

        if ($ladderHistory == null)
            $request->session()->flash('error', 'Unabled to find ladder history');

        $playerCache = \App\Models\PlayerCache::where('player_id', '=', $playerId)
            ->where('ladder_history_id', '=', $ladderHistoryId)
            ->first();

        if ($playerCache == null)
            $request->session()->flash('error', 'Unabled to find player cache');

        $player = \App\Models\Player::find($playerId);
        if ($player == null)
            $request->session()->flash('error', 'Unabled to find player');

        //Query for the player's game reports from the ladder history month
        $playerGameReports = \App\Models\PlayerGameReport::where('player_id', '=', $playerId)
            ->where('created_at', '<', $ladderHistory->ends)
            ->where('created_at', '>', $ladderHistory->starts)->get();

        //reset player's points from games played using backupPts
        foreach ($playerGameReports as $playerGameReport)
        {
            if ($playerGameReport->backupPts != 0)
            {
                $playerGameReport->points = $playerGameReport->backupPts;
            }
            $playerGameReport->backupPts = 0;
            $playerGameReport->save();
        }

        $playerCache->points = $player->points($ladderHistory);
        $playerCache->save();

        $request->session()->flash('success', "Player games have been reset");
        return redirect()->back();
    }

    public function getPlayerRatings(Request $request, $ladderAbbreviation = null)
    {
        if ($ladderAbbreviation == null)
        {
            $ladderAbbreviation = GameHelper::$GAME_BLITZ;
        }

        $ladder = Ladder::where("abbreviation", $ladderAbbreviation)->first();

        if ($request->search)
        {
            $byPlayer = Player::where("username", "like", "%" . $request->search . "%")
                ->where("ladder_id", $ladder->id)
                ->get();

            if ($byPlayer == null)
            {
                $request->session()->flash('error', "Player " . $request->search . " not found");
                return redirect()->back();
            }

            $users = User::join("user_ratings as ur", "ur.user_id", "=", "users.id")
                ->orderBy("ur.rating", "DESC")
                ->where("ur.ladder_id", $ladder->id)
                ->where(function ($query)
                {
                    $query->whereNull("users.primary_user_id")
                        ->orWhereColumn("users.primary_user_id", "users.id");
                })
                ->whereIn("users.id", $byPlayer->pluck("user_id"))
                ->select(["users.*", "ur.rating", "ur.rated_games", "ur.deviation"])
                ->paginate(50);
        }
        else
        {
            $users = User::join("user_ratings as ur", "ur.user_id", "=", "users.id")
                ->orderBy("ur.rating", "DESC")
                ->where("ur.ladder_id", $ladder->id)
                ->where(function ($query)
                {
                    $query->whereNull("users.primary_user_id")
                        ->orWhereColumn("users.primary_user_id", "users.id");
                })
                ->select(["users.*", "ur.rating", "ur.rated_games", "ur.deviation"])
                ->paginate(50);
        }

        $history = $ladder->currentHistory();
        $ladders = Ladder::all();

        return view("admin.players.ratings", [
            "ladder" => $ladder,
            "users" => $users,
            "ladders" => $ladders,
            "history" => $history,
            "abbreviation" => $ladderAbbreviation,
            "search" => $request->search
        ]);
    }

    public function updateUserLadderTier(Request $request)
    {
        $ladder = Ladder::where("id", $request->ladder_id)->first();
        if ($ladder == null)
        {
            $request->session()->flash('error', "Ladder not found");
            return redirect()->back();
        }

        $user = User::find($request->user_id);
        if ($user == null)
        {
            $request->session()->flash('error', "User not found");
            return redirect()->back();
        }

        $userTier = $user->getUserLadderTier($ladder);
        if ($request->tier == 1 || $request->tier == 2)
        {
            $userTier->tier = $request->tier;
        }

        $userCanPlayBothTiers = $request->canPlayBothTiers;
        if ($userCanPlayBothTiers == "on")
        {
            $userTier->both_tiers = true;
        }
        else
        {
            $userTier->both_tiers = false;
        }
        $userTier->save();

        // Trigger cache update
        $history = $ladder->currentHistory();
        if ($history)
        {
            $updates = \App\Models\PlayerCache::where("ladder_history_id", '=', $history->id)->get();
            foreach ($updates as $update)
            {
                $update->mark();
            }
        }

        $request->session()->flash('success', "User Tier updated");
        return redirect()->back();
    }

    public function editPlayerName(Request $request, $ladderId, $playerId)
    {
        if (is_string($request->input('player_name')))
        {
            $request->merge(['player_name' => trim($request->input('player_name'))]);
        }

        $maxLength = \App\Models\Ladder::find($ladderId)?->nicknameMaxLength() ?? \App\Models\Ladder::NICKNAME_MAX_LENGTH;

        try
        {
            $this->validate($request, [
                'player_name' => 'required|string|regex:/^[a-zA-Z0-9_\[\]\{\}\^\`\-\\x7c]+$/|max:' . $maxLength, //\x7c = | aka pipe
            ]);
        }
        catch (ValidationException $e)
        {
            Log::error('Validation failed', [
                'url' => $request->fullUrl(),
                'errors' => $e->errors(),
                'input' => $request->all(),
            ]);

            throw $e;
        }

        $newName = $request->player_name;

        $player = Player::where('id', $playerId)
            ->where('ladder_id', $ladderId)
            ->first();

        if ($player == null)
        {
            Log::error("No existing player found with this player id: $playerId");
            $request->session()->flash('error', "No existing player found with this player id");
            return redirect()->back();
        }

        $oldName = $player->username;

        $history = LadderHistory::where('id', $request->history_id)->first();

        //check if this name already belongs to another player in this ladder
        $existing_players_count = Player::where('username', $newName)
            ->where('ladder_id', $history->ladder->id)
            ->where('id', '!=', $player->id)
            ->count();
        if ($existing_players_count > 0)
        {
            Log::error("Username $newName is already taken for this ladder.");
            $request->session()->flash('error', "Username $newName is already taken for this ladder.");
            return redirect()->back();
        }

        DB::transaction(function () use ($request, $player, $oldName, $newName)
        {
            $player->username = $newName;
            $player->save();

            PlayerCache::where('player_id', $player->id)->update(['player_name' => $newName]);

            activity()
                ->causedBy($request->user())
                ->performedOn($player)
                ->event('player_renamed')
                ->withProperties([
                    'old_name' => $oldName,
                    'new_name' => $newName,
                    'ladder_id' => $player->ladder_id,
                ])
                ->log('Player renamed');
        });

        $url = URLHelper::getPlayerProfileUrl($history, $player->username);
        $request->session()->flash('success', "Player name has been updated to " . $player->username);
        Log::info("Successfully updated player '$oldName' to '$newName'");
        return redirect()->to($url);
    }

    /**
     * TODO this method currently unused, create a possible view to see this data
     */
    public function fetchBails(Request $request)
    {
        $ladder = \App\Models\Ladder::where('abbreviation', $request->abbreviation)->first();

        if ($ladder == null)
            abort(404);

        $ladderHistory = $ladder->currentHistory();

        $bailedGames = $this->adminService->fetchBailedGames($ladderHistory)->get();
    }


    /**
     * For points for games, where both player got zero points or both players gained points.
     */
    public function fixPoints(Request $request)
    {
        $inputs = $request->validate([
            'game_id' => 'required|exists:games,id',
            'game_report_id' => 'required|exists:game_reports,id',
            'mode' => 'required|in:zero_for_loser,fix_points',
            'player_points' => 'required_if:mode,fix_points|array'
        ]);


        $report = GameReport::with('playerGameReports')->findOrFail($inputs['game_report_id']);

        if ($report->playerGameReports->count() !== 2)
        {
            return back()->with('error', 'Cannot fix games with more or less than 2 players.');
        }

        foreach ($report->playerGameReports as $pgr)
        {
            if ($inputs['mode'] === 'fix_points')
            {
                $submittedPoints = $inputs['player_points'];
                $playerId = $pgr->player_id;
                if (!isset($submittedPoints[$playerId]))
                {
                    return back()->with('error', 'No points submitted for ' . $playerId . '.');
                }
                $pgr->points = (int)$submittedPoints[$playerId];
            }
            elseif ($inputs['mode'] === 'zero_for_loser')
            {
                if (!$pgr->won && $pgr->points > 0)
                {
                    $pgr->points = 0;
                }
            }
            $pgr->save();
        }

        Log::info('Fixed points: ', [
            'game_id' => $inputs['game_id'],
            'report_id' => $report->id,
            'by_admin' => auth()->id(),
        ]);

        return back()->with('success', 'Points fixed.');
    }

    /**
     * Simplified points calculation for ladder games. Only used to fix broken game results. 
     */
    public function awardedPointsPreview(GameReport $gameReport, LadderHistory $history): array
    {
        $playerGameReports = $gameReport->playerGameReports()->with('player')->get();

        if ($playerGameReports->count() !== 2)
        {
            return [];
        }

        $winner = $playerGameReports->firstWhere(fn($pgr) => $pgr->wonOrDisco());
        $loser = $playerGameReports->firstWhere(fn($pgr) => !$pgr->wonOrDisco());

        if (!$winner || !$loser)
        {
            return [];
        }

        $rules = $history->ladder->qmLadderRules;
        $pointService = new \App\Http\Services\PointService();

        $winnerCache = $winner->player->playerCache($history->id);
        $winnerCurrentPts = $winnerCache ? $winnerCache->points : 0;
        $loserCache = $loser->player->playerCache($history->id);
        $loserCurrentPts = $loserCache ? $loserCache->points : 0;

        $winnerRating = (new \App\Http\Services\PlayerService())->findUserRatingByPlayerId($winner->player_id);
        $loserRating = (new \App\Http\Services\PlayerService())->findUserRatingByPlayerId($loser->player_id);

        $winnerPoints = $pointService->calculatePoints([
            'draw'               => false,
            'hasWinner'          => true,
            'myTeamWon'          => true,
            'allyPts'            => $winner->player->pointsBefore($history, $winner->game_id),
            'enemyPts'           => $loser->player->pointsBefore($history, $loser->game_id),
            'allyElo'            => $winnerRating->rating,
            'enemyElo'           => $loserRating->rating,
            'allyCount'          => 1,
            'enemyCount'         => 1,
            'allyDeviationSum'   => $winnerRating->deviation,
            'enemyDeviationSum'  => $loserRating->deviation,
            'enemyGamesSum'      => $loser->player->totalGames($history),
            'currentPoints'      => $winnerCurrentPts,
            'wol_k'              => $rules->wol_k,
            'upset_k'            => $rules->upset_k,
            'upset_k_loser_multiplier' => $rules->upset_k_loser_multiplier,
            'fixed_points'       => $rules->fixed_points,
            'no_negative_points' => $rules->no_negative_points,
        ]);

        $loserPoints = $pointService->calculatePoints([
            'draw'               => false,
            'hasWinner'          => true,
            'myTeamWon'          => false,
            'allyPts'            => $loser->player->pointsBefore($history, $loser->game_id),
            'enemyPts'           => $winner->player->pointsBefore($history, $winner->game_id),
            'allyElo'            => $loserRating->rating,
            'enemyElo'           => $winnerRating->rating,
            'allyCount'          => 1,
            'enemyCount'         => 1,
            'allyDeviationSum'   => $loserRating->deviation,
            'enemyDeviationSum'  => $winnerRating->deviation,
            'enemyGamesSum'      => $winner->player->totalGames($history),
            'currentPoints'      => $loserCurrentPts,
            'wol_k'              => $rules->wol_k,
            'upset_k'            => $rules->upset_k,
            'upset_k_loser_multiplier' => $rules->upset_k_loser_multiplier,
            'fixed_points'       => $rules->fixed_points,
            'no_negative_points' => $rules->no_negative_points,
        ]);

        if ($loserPoints > 0)
        {
            $loserPoints = 0;
        }

        return [
            [
                'player_id' => $winner->player->id,
                'player' => $winner->player->username,
                'calculated_points' => $winnerPoints,
                'won' => true,
            ],
            [
                'player_id' => $loser->player->id,
                'player' => $loser->player->username,
                'calculated_points' => $loserPoints,
                'won' => false,
            ]
        ];
    }

    public function getObservedGames(Request $request, $ladderAbbreviation = null)
    {
        $startTime = microtime(true);

        $ladder = Ladder::where('abbreviation', $ladderAbbreviation)->first();
        if ($ladder == null)
        {
            abort(404, 'Ladder not found');
        }

        $ladderHistoryShort = $request->query('ladderHistoryShort');
        if ($ladderHistoryShort)
        {
            $ladderHistory = LadderHistory::where('ladder_id', $ladder->id)
                ->where('short', $ladderHistoryShort)
                ->first();
        }
        else
        {
            $ladderHistory = $ladder->currentHistory();
        }
        if (!$ladderHistory)
        {
            abort(404, 'Ladder history not found');
        }

        // list of players and observers from previous games for this ladder history
        $observedGames = Game::with([
            'players.player.user',     // ✅ loads player + user
            'observers.player.user'    // ✅ loads observer + user
        ])
            ->where('ladder_history_id', $ladderHistory->id)
            ->whereHas('observers')       // ✅ only games that actually have observers
            ->paginate(10);

        // to populate a dropdown and user can pick which history to view observed games
        $histories = LadderHistory::where('ladder_id', $ladder->id)
            ->where('starts', '<=', now())
            ->orderBy('ends', 'DESC')
            ->select('short')
            ->get();

        $endTime = microtime(true);
        $duration = $endTime - $startTime;
        $durationRounded = round($duration, 1);
        Log::info('getObservedGames duration', [
            'duration_seconds' => $durationRounded,
            'ladderAbbreviation' => $ladderAbbreviation,
            'ladderHistoryShort' => $ladderHistoryShort
        ]);

        return view("admin.observed-games", [
            "observedGames" => $observedGames,
            "ladderHistory" => $ladderHistory,
            "histories" => $histories,
            "ladder" => $ladder,
            "ladderHistoryShort" => $ladderHistoryShort
        ]);
    }
}

function ini_to_b($string)
{
    if ($string == "Null") return null;
    if ($string == "Random") return -1;
    return $string == "Yes" ? true : false;
}
