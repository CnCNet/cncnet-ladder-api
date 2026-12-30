<?php

namespace Tests\Feature\MatchReports;

use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use App\Services\MatchReports\DiscordMatchReportFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiscordMatchReportFormatterTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMatch();
    }

    private function payload(MatchReport $report, bool $opensThread = true, ?MatchReportMessage $message = null): array
    {
        $message ??= MatchReportMessage::where('match_report_id', $report->id)->orderBy('id')->firstOrFail();

        return app(DiscordMatchReportFormatter::class)->payload($message->fresh(), $opensThread);
    }

    private function field(array $payload, string $name): string
    {
        return collect($payload['embeds'][0]['fields'])->firstWhere('name', $name)['value'];
    }

    public function test_thread_title_names_the_player_or_the_game_and_carries_the_configured_tag(): void
    {
        $this->configureWebhook(['griefing' => '555']);

        $payload = $this->payload($this->makeReport($this->users['alice']));
        $this->assertSame('bob - Griefing', $payload['thread_name']);
        $this->assertSame(['555'], $payload['applied_tags']);

        $game = $this->makeGame(['alice', 'bob']);
        $untagged = $this->payload($this->makeReport($this->users['alice'], ['reported_player_id' => null, 'tag' => 'bad_fps'], game: $game));
        $this->assertSame("Game {$game->id} - Bad FPS", $untagged['thread_name']);
        $this->assertArrayNotHasKey('applied_tags', $untagged);
    }

    public function test_a_reply_has_no_thread_title_or_tag(): void
    {
        $this->configureWebhook(['griefing' => '555']);

        $payload = $this->payload($this->makeReport($this->users['alice']), false);

        $this->assertArrayNotHasKey('thread_name', $payload);
        $this->assertArrayNotHasKey('applied_tags', $payload);
    }

    public function test_another_report_in_the_thread_repeats_only_what_can_differ(): void
    {
        $payload = $this->payload($this->makeReport($this->users['alice'], [], 'me too'), false);

        $this->assertSame('me too', $payload['content']);
        $this->assertSame(['Reported player', 'Tag', 'Reporter'], array_column($payload['embeds'][0]['fields'], 'name'));
        $this->assertSame('alice', $this->field($payload, 'Reporter'));
    }

    public function test_a_follow_up_is_only_the_writer_and_the_text(): void
    {
        $report = $this->makeReport($this->users['alice']);
        $followUp = $this->makeFollowUp($report, 'one *more* thing');

        $payload = $this->payload($report, false, $followUp);

        $this->assertSame('**alice:** one \\*more\\* thing', $payload['content']);
        $this->assertArrayNotHasKey('embeds', $payload);
        $this->assertSame(['parse' => []], $payload['allowed_mentions']);
    }

    public function test_the_post_contains_the_match_details_and_message(): void
    {
        DB::table('users')->where('id', $this->users['alice']->id)->update(['alias' => 'AliceAlias']);

        $payload = $this->payload($this->makeReport($this->users['alice'], [], 'see the video'));

        $embed = $payload['embeds'][0];
        $this->assertSame(route('ladder.game', [$this->history->short, 'tl', $this->game->id]), $embed['url']);
        $this->assertSame('see the video', $payload['content']);
        $this->assertSame('alice, bob', $this->field($payload, 'Players'));
        $this->assertSame('bob', $this->field($payload, 'Reported player'));
        $this->assertNotSame('Unknown', $this->field($payload, 'Map'));
        $this->assertSame('Griefing', $this->field($payload, 'Tag'));
        $this->assertSame('AliceAlias', $this->field($payload, 'Reporter'));
        $this->assertArrayNotHasKey('description', $embed);
    }

    public function test_a_reporter_without_an_alias_is_shown_by_player_name_or_user_number(): void
    {
        DB::table('users')->where('id', $this->users['alice']->id)->update(['name' => 'Alice Account']);
        $played = $this->payload($this->makeReport($this->users['alice']));
        $this->assertSame('alice', $this->field($played, 'Reporter'));

        $carol = $this->makeUser('carolaccount');
        $watched = $this->payload($this->makeReport($carol, game: $this->makeGame(['alice', 'bob'])));
        $this->assertSame("Ladder user #{$carol->id}", $this->field($watched, 'Reporter'));
        $json = json_encode($watched);
        $this->assertStringNotContainsString('carolaccount', $json);
        $this->assertStringNotContainsString('test.com', $json);
    }

    public function test_an_anonymous_report_and_follow_up_say_nothing_about_the_reporter(): void
    {
        $carol = $this->makeUser('carolaccount');
        DB::table('users')->where('id', $carol->id)->update(['alias' => 'CarolAlias']);
        $this->makePlayerForLadder('carolplayer', $this->ladder, $carol);
        $report = $this->makeReport($carol, ['is_anonymous' => true]);
        $followUp = $this->makeFollowUp($report);

        $first = $this->payload($report);
        $second = $this->payload($report, false, $followUp);
        $this->assertSame('Anonymous', $this->field($first, 'Reporter'));
        $this->assertSame('**Anonymous:** more', $second['content']);

        foreach ([$first, $second] as $payload)
        {
            $json = json_encode($payload);
            foreach (['CarolAlias', 'carolaccount', 'carolplayer', 'test.com', "Ladder user #{$carol->id}"] as $secret)
            {
                $this->assertStringNotContainsString($secret, $json);
            }
        }
    }

    public function test_mentions_are_off_and_markdown_shows_literally_while_plain_links_stay_intact(): void
    {
        $body = "@everyone <@123> **bold** [x](http://a.example)\n# title\n1. item\nsee https://c.example/a_b-c#d "
            . 'http://e.example/[y](http://f.example)';

        $payload = $this->payload($this->makeReport($this->users['alice'], [], $body));
        $text = $payload['content'];

        $this->assertSame(['parse' => []], $payload['allowed_mentions']);
        $this->assertStringContainsString('\<@123\>', $text);
        $this->assertStringContainsString('\*\*bold\*\*', $text);
        $this->assertStringContainsString('\[x\](http://a.example)', $text);
        $this->assertStringContainsString('\# title', $text);
        $this->assertStringContainsString('1\. item', $text);
        $this->assertStringContainsString('https://c.example/a_b-c#d', $text);
        $this->assertStringContainsString('http://e.example/\[y\](http://f.example)', $text);
    }

    public function test_worst_case_lengths_stay_within_discords_limits(): void
    {
        $name = str_repeat('_', 255);
        DB::table('players')->whereIn('id', [$this->players['alice']->id, $this->players['bob']->id])->update(['username' => $name]);

        $payload = $this->payload($this->makeReport($this->users['alice'], [], str_repeat('*', 1000)));

        $this->assertLessThanOrEqual(100, mb_strlen($payload['thread_name']));
        $this->assertSame(2000, mb_strlen($payload['content']));
        $report = MatchReport::sole();
        $followUp = $this->payload($report, false, $this->makeFollowUp($report, str_repeat('*', 1000)));
        $this->assertLessThanOrEqual(2000, mb_strlen($followUp['content']));

        foreach ($payload['embeds'][0]['fields'] as $field)
        {
            $this->assertLessThanOrEqual(1024, mb_strlen($field['value']), $field['name']);
        }
    }
}
