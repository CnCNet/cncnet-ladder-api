<?php

namespace Tests\Feature\MatchReports;

use App\Models\Ban;
use App\Models\Game;
use App\Models\GameReport;
use App\Models\Ladder;
use App\Models\LadderAdmin;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Models\MatchReportThread;
use App\Models\Player;
use App\Models\QmMap;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\Qm\MatchRequest\QmPlayerHelper;

trait MatchReportTestHelpers
{
    use QmPlayerHelper;

    private const WEBHOOK_TOKEN = 'secret-token-abc';
    private const WEBHOOK_URL = 'https://discord.test/api/webhooks/1/secret-token-abc';

    private Ladder $ladder;
    private $history;
    private Game $game;

    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, Player> */
    private array $players = [];

    /**
     * A played match between alice and bob on a ladder with match reports on. No webhook is configured.
     */
    private function setUpMatch(array $names = ['alice', 'bob']): void
    {
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.discord_match_reports' => ['webhook_url' => null, 'tags' => []]]);

        $this->ladder = $this->makeLadder(count($names), count($names) > 2);
        $this->setSwitch(true);
        $this->history = $this->makeLadderHistory($this->ladder);

        foreach ($names as $name)
        {
            $this->users[$name] = $this->makeUser($name);
            $this->players[$name] = $this->makePlayerForLadder($name, $this->ladder, $this->users[$name]);
        }

        $this->game = $this->makeGame($names);
    }

    private function setSwitch(bool $on): void
    {
        DB::table('ladders')->where('id', $this->ladder->id)->update(['match_reports_enabled' => $on]);
        $this->ladder->refresh();
    }

    private function makeGame(array $names, array $spectators = []): Game
    {
        $qmMap = QmMap::where('ladder_id', $this->ladder->id)->first();
        $game = Game::find($this->makeQmMatch($this->ladder, $qmMap)->game_id);
        $game->ladder_history_id = $this->history->id;
        $game->qm_map_id = $qmMap->id;
        $game->save();

        $reportId = $this->insertGameReport($game, $this->players[$names[0]]->id);
        foreach ([...$names, ...$spectators] as $i => $name)
        {
            DB::table('player_game_reports')->insert([
                'game_id' => $game->id,
                'game_report_id' => $reportId,
                'player_id' => $this->players[$name]->id,
                'local_id' => $i,
                'local_team_id' => $i,
                'points' => 0,
                'stats_id' => 0,
                'disconnected' => 0,
                'no_completion' => 0,
                'quit' => 0,
                'won' => $i === 0 ? 1 : 0,
                'draw' => 0,
                'defeated' => 0,
                'spectator' => in_array($name, $spectators, true) ? 1 : 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $game->game_report_id = $reportId;
        $game->save();

        return $game->fresh();
    }

    private function insertGameReport(Game $game, int $playerId, bool $best = true): int
    {
        return DB::table('game_reports')->insertGetId([
            'game_id' => $game->id,
            'player_id' => $playerId,
            'best_report' => $best ? 1 : 0,
            'manual_report' => 0,
            'duration' => 100,
            'valid' => 1,
            'finished' => 1,
            'fps' => 60,
            'oos' => 0,
            'clan_id' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function link(User $primary, User $duplicate): void
    {
        DB::table('users')->whereIn('id', [$primary->id, $duplicate->id])->update(['primary_user_id' => $primary->id]);
        $primary->refresh();
        $duplicate->refresh();
    }

    private function ban(User $user, $expires, int $type = 1): Ban
    {
        return Ban::create([
            'admin_id' => $user->id,
            'user_id' => $user->id,
            'ban_type' => $type,
            'internal_note' => 'note',
            'plubic_reason' => 'reason',
            'expires' => $expires,
        ]);
    }

    private function makeMod(string $name, ?Ladder $ladder = null): User
    {
        $user = $this->makeUser($name);
        $admin = LadderAdmin::findOrCreate($user->id, ($ladder ?? $this->ladder)->id);
        $admin->admin = false;
        $admin->moderator = true;
        $admin->tester = false;
        $admin->save();

        return $user;
    }

    /** Stores a report and its first message directly, bypassing the submission rules. */
    private function makeReport(User $user, array $attributes = [], string $body = 'they griefed', ?array $links = null, ?Game $game = null): MatchReport
    {
        $game ??= $this->game;
        $thread = MatchReportThread::firstOrCreate(['game_id' => $game->id]);
        $report = MatchReport::create(array_merge([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'primary_user_id' => $user->primaryId(),
            'reported_player_id' => $this->players['bob']->id ?? null,
            'tag' => 'griefing',
            'is_anonymous' => false,
        ], $attributes));

        $this->addMessageRow($thread, $report, MatchReportMessage::KIND_REPORT, $body, $links);

        return $report;
    }

    private function makeFollowUp(MatchReport $report, string $body = 'more', ?array $links = null): MatchReportMessage
    {
        $thread = MatchReportThread::where('game_id', $report->game_id)->firstOrFail();

        return $this->addMessageRow($thread, $report, MatchReportMessage::KIND_FOLLOW_UP, $body, $links);
    }

    private function addMessageRow(MatchReportThread $thread, ?MatchReport $report, string $kind, ?string $body, ?array $links): MatchReportMessage
    {
        return MatchReportMessage::create([
            'match_report_thread_id' => $thread->id,
            'match_report_id' => $report?->id,
            'kind' => $kind,
            'body' => $body,
            'evidence_links' => $links,
        ]);
    }

    private function configureWebhook(array $tags = []): void
    {
        config(['services.discord_match_reports' => ['webhook_url' => self::WEBHOOK_URL, 'tags' => $tags]]);
    }

    private function newReportBody(array $overrides = []): array
    {
        return array_merge([
            'reported_player_id' => $this->players['bob']->id,
            'tag' => 'griefing',
            'message' => 'bob griefed the game',
            'evidence_links' => [],
            'anonymous' => false,
        ], $overrides);
    }
}
