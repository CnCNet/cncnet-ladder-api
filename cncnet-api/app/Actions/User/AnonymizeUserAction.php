<?php

namespace App\Actions\User;

use App\DataTransferObjects\AnonymizationResult;
use App\Http\Services\AvatarService;
use App\Mail\AccountAnonymizedMail;
use App\Models\Ban;
use App\Models\BanEvasionHash;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\Player;
use App\Models\PlayerCache;
use App\Models\User;
use App\Models\UserSettings;
use App\Services\Account\AccountDeletionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Scrubs a user's personal data in place (GDPR erasure) for the user and every
 * duplicate account in their group. Users, players, games, points and ratings stay.
 */
class AnonymizeUserAction
{
    public function __construct(
        private AccountDeletionService $deletionService,
        private PlayerNameGenerator $names,
        private AvatarService $avatarService,
    ) {
    }

    /**
     * @param bool $onlyIfDue Scheduled path: skip unless a member's deletion is still pending and due
     *                        when read under the lock (the user may have cancelled in the meantime).
     */
    public function execute(User $user, bool $onlyIfDue = false): AnonymizationResult
    {
        $captured = DB::transaction(function () use ($user, $onlyIfDue)
        {
            $group = $this->lockGroup($user);
            $members = $group->filter(fn (User $u) => !$u->isAnonymized())->values();

            if ($members->isEmpty())
            {
                return null;
            }

            if ($onlyIfDue && !$members->contains(fn (User $u) => $u->deletion_scheduled_for !== null && $u->deletion_scheduled_for <= now()))
            {
                return null;
            }

            // Captured from the locked set; used only after the commit.
            $memberIds = $members->pluck('id');
            $playerIds = Player::whereIn('user_id', $memberIds)->pluck('id');
            $captured = [
                'members' => $members,
                'emails' => $members->mapWithKeys(fn (User $u) => [$u->id => $u->email]),
                'avatarPaths' => $members->pluck('avatar_path')->filter()->values(),
                'ladderIds' => Player::whereIn('user_id', $memberIds)->pluck('ladder_id')
                    ->merge(DB::table('irc_players')->whereIn('player_id', $playerIds)->pluck('ladder_id'))
                    ->unique()->values(),
            ];

            $this->storeBanEvasionHashes($group, $members);

            foreach ($members as $member)
            {
                $originalEmail = $member->email;
                $this->scrubUser($member);
                $this->renamePlayers($member);
                $this->deletePersonalRows($member, $originalEmail);
            }

            $this->scrubQmConnectionData($playerIds);
            $this->eraseMatchReportText($memberIds);
            // The whole group: a ballot may be held under an account erased earlier.
            $this->eraseMapPollComments($group->pluck('id'));
            $this->deletionService->removeQueueEntries($members);

            return $captured;
        });

        if ($captured === null)
        {
            return new AnonymizationResult([]);
        }

        $members = $captured['members'];
        $emails = $captured['emails'];
        $avatarPaths = $captured['avatarPaths'];
        $ladderIds = $captured['ladderIds'];

        // Everything below runs only when the transaction committed.
        foreach ($avatarPaths as $path)
        {
            $this->avatarService->delete($path);
        }

        foreach ($ladderIds as $ladderId)
        {
            Cache::forget("getPlayerNames/{$ladderId}");
        }

        foreach ($emails->unique() as $id => $email)
        {
            try
            {
                Mail::to($email)->send(new AccountAnonymizedMail());
            }
            catch (Throwable $e)
            {
                Log::error("Account anonymized but completion email failed for user #{$id}");
            }
        }

        $userIds = $members->pluck('id')->all();
        Log::info('Anonymized users', ['user_ids' => $userIds]);

        return new AnonymizationResult($userIds);
    }

    /**
     * Resolves the user's duplicate group with a locking read, so overlapping runs serialize.
     */
    private function lockGroup(User $user): Collection
    {
        $primaryId = $user->primaryId();

        return User::where('primary_user_id', $primaryId)
            ->orWhere('id', $primaryId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function storeBanEvasionHashes(Collection $group, Collection $members): void
    {
        $hasActiveBan = Ban::whereIn('user_id', $group->pluck('id'))
            ->where('expires', '>', now())
            ->exists();

        if (!$hasActiveBan)
        {
            return;
        }

        foreach ($members as $member)
        {
            $rows = [[BanEvasionHash::TYPE_EMAIL, $member->email]];

            $ips = DB::table('ip_address_histories')
                ->join('ip_addresses', 'ip_addresses.id', '=', 'ip_address_histories.ip_address_id')
                ->where('ip_address_histories.user_id', $member->id)
                ->pluck('ip_addresses.address');

            if ($member->ip_address_id)
            {
                $ips = $ips->merge(DB::table('ip_addresses')->where('id', $member->ip_address_id)->pluck('address'));
            }
            foreach ($ips->filter()->unique() as $address)
            {
                $rows[] = [BanEvasionHash::TYPE_IP, $address];
            }

            $qmIds = DB::table('qm_user_ids')->where('user_id', $member->id)->pluck('qm_user_id');
            foreach ($qmIds->filter()->unique() as $qmId)
            {
                $rows[] = [BanEvasionHash::TYPE_QM_USER_ID, $qmId];
            }

            foreach ($rows as [$type, $value])
            {
                BanEvasionHash::create([
                    'type' => $type,
                    'hash' => BanEvasionHash::hashValue($type, $value),
                    'source_user_id' => $member->id,
                ]);
            }
        }
    }

    private function scrubUser(User $member): void
    {
        $member->name = "Deleted User #{$member->id}";
        $member->alias = "Deleted User #{$member->id}";
        $member->email = "deleted+{$member->id}@invalid";
        $member->password = Hash::make(Str::random(64));
        $member->remember_token = null;
        $member->discord_profile = null;
        $member->youtube_profile = null;
        $member->twitch_profile = null;
        $member->avatar_path = null;
        $member->ip_address_id = null;
        $member->anonymized_at = now();
        $member->save();
    }

    private function renamePlayers(User $member): void
    {
        foreach (Player::where('user_id', $member->id)->get() as $player)
        {
            $player->username = $this->names->uniqueDeletedName();
            $player->save();

            PlayerCache::where('player_id', $player->id)->update(['player_name' => $player->username]);

            DB::table('irc_players')
                ->where('player_id', $player->id)
                ->update(['username' => $player->username, 'updated_at' => now()]);
        }
    }

    /**
     * Query-builder deletes only, so no model events record the old values.
     */
    private function deletePersonalRows(User $member, string $originalEmail): void
    {
        foreach (['email_verifications', 'irc_associations', 'ip_address_histories', 'qm_user_ids', 'user_settings'] as $table)
        {
            DB::table($table)->where('user_id', $member->id)->delete();
        }
        DB::table('password_resets')->where('email', $originalEmail)->delete();

        $settings = new UserSettings();
        $settings->user_id = $member->id;
        $settings->save();
    }

    /**
     * Erases what the members wrote in match reports and stops anything still waiting to be posted.
     * Reports stay; copies already posted to Discord are not touched.
     */
    private function eraseMatchReportText(Collection $memberIds): void
    {
        $messages = fn () => MatchReportMessage::whereIn(
            'match_report_id',
            MatchReport::whereIn('user_id', $memberIds)->select('id')
        );

        $messages()->pending()->update(['failed_at' => now(), 'next_attempt_at' => null, 'last_error' => 'Account deleted']);
        $messages()->update(['body' => null]);
    }

    /** Erases the comments on map poll ballots. The votes stay in the totals. */
    private function eraseMapPollComments(Collection $groupIds): void
    {
        // Deploys do not run migrations.
        if (!Schema::hasTable('map_poll_ballots'))
        {
            return;
        }

        // Not through the model: updated_at decides which of a group's ballots counts.
        DB::table('map_poll_ballots')
            ->where(fn ($q) => $q->whereIn('user_id', $groupIds)->orWhereIn('primary_user_id', $groupIds))
            ->update(['comment' => null]);
    }

    /**
     * Removes the connection details of the group's players from past QM matches.
     * Matches, results and points stay.
     */
    private function scrubQmConnectionData(Collection $playerIds): void
    {
        DB::table('qm_match_players')
            ->whereIn('player_id', $playerIds)
            ->update([
                'ip_address_id' => null,
                'ipv6_address_id' => null,
                'lan_address_id' => null,
                'port' => null,
                'ipv6_port' => null,
                'lan_port' => null,
            ]);

        DB::table('qm_connection_stats')->whereIn('player_id', $playerIds)->delete();
    }
}
