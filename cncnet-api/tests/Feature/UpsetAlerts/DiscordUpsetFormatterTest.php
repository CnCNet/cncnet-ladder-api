<?php

namespace Tests\Feature\UpsetAlerts;

use App\Models\Game;
use App\Models\Map;
use App\Models\QmMap;
use App\Services\UpsetAlerts\DiscordUpsetFormatter;
use App\Services\UpsetAlerts\UpsetDetector;
use App\Services\UpsetAlerts\UpsetQuotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DiscordUpsetFormatterTest extends TestCase
{
    use RefreshDatabase;
    use UpsetAlertTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUpsetLadder();
    }

    private function payload(Game $game): array
    {
        $game = Game::find($game->id);

        return app(DiscordUpsetFormatter::class)->payload($game, app(UpsetDetector::class)->teams($game));
    }

    private function fields(array $payload): array
    {
        return array_column($payload['embeds'][0]['fields'], 'value', 'name');
    }

    private function setCountry(Game $game, string $name, int $country): void
    {
        $row = DB::table('player_game_reports')
            ->where('game_report_id', $game->game_report_id)
            ->where('player_id', $this->player($name, $this->ladder)->id)
            ->first();
        $statsId = DB::table('stats2')->insertGetId(['cty' => $country, 'player_game_report_id' => $row->id]);
        DB::table('player_game_reports')->where('id', $row->id)->update(['stats_id' => $statsId]);
    }

    private function mapOf(Game $game): Map
    {
        return QmMap::find($game->qm_map_id)->map;
    }

    public function test_the_message_shows_teams_countries_points_duration_map_and_link(): void
    {
        $game = $this->makeUpsetGame();
        foreach (['alice' => 6, 'bob' => 0, 'carol' => 7, 'dave' => 2] as $name => $country)
        {
            $this->setCountry($game, $name, $country);
        }
        DB::table('qm_maps')->where('id', $game->qm_map_id)->update(['description' => 'Yin Yang LE']);

        $embed = $this->payload($game)['embeds'][0];
        $fields = $this->fields($this->payload($game));

        $this->assertSame("🟢 alice (🇮🇶 Iraq) **+92**\n🟢 bob (🇺🇸 America) **+92**", $fields['🏆 Winners']);
        $this->assertSame("🔴 carol (🇨🇺 Cuba) **-78**\n🔴 dave (🇫🇷 France) **-78**", $fields['💀 Losers']);
        $this->assertSame('Yin Yang LE', $fields['🗺️ Map']);
        $this->assertSame('05:32', $fields['⏱️ Duration']);
        $this->assertSame(route('ladder.game', [$this->history->short, 'ra2-2v2', $game->id]), $embed['url']);
        $this->assertSame('https://ladder.cncnet.org/images/maps/yr/' . $this->mapOf($game)->hash . '.png', $embed['image']['url']);
    }

    public function test_a_player_without_stats_or_with_an_unknown_country_has_no_country(): void
    {
        $game = $this->makeUpsetGame();
        $this->setCountry($game, 'bob', 42);

        $this->assertSame("🟢 alice **+92**\n🟢 bob **+92**", $this->fields($this->payload($game))['🏆 Winners']);
    }

    public function test_the_message_is_titled_as_an_upset_alert_with_a_gold_side_bar(): void
    {
        $game = $this->makeUpsetGame();

        $embed = $this->payload($game)['embeds'][0];

        $this->assertSame('🚨 UPSET Alert!', $embed['title']);
        $this->assertSame(0xFFD700, $embed['color']);
        $this->assertSame(route('ladder.game', [$this->history->short, 'ra2-2v2', $game->id]), $embed['url']);
        $this->assertSame(['🏆 Winners', '💀 Losers', '🗺️ Map', '⏱️ Duration'], array_column($embed['fields'], 'name'));
    }

    public static function flags(): array
    {
        return [
            'America' => [0, '🇺🇸 America'],
            'Korea' => [1, '🇰🇷 Korea'],
            'France' => [2, '🇫🇷 France'],
            'Germany' => [3, '🇩🇪 Germany'],
            'Great Britain' => [4, '🇬🇧 Great Britain'],
            'Libya' => [5, '🇱🇾 Libya'],
            'Iraq' => [6, '🇮🇶 Iraq'],
            'Cuba' => [7, '🇨🇺 Cuba'],
            'Russia' => [8, '🇷🇺 Russia'],
            'Yuri, which has none' => [9, 'Yuri'],
        ];
    }

    #[DataProvider('flags')]
    public function test_a_country_is_shown_with_its_flag(int $country, string $shown): void
    {
        $game = $this->makeUpsetGame();
        $this->setCountry($game, 'alice', $country);

        $this->assertStringStartsWith("🟢 alice ({$shown}) **+92**\n", $this->fields($this->payload($game))['🏆 Winners']);
    }

    public static function durations(): array
    {
        return [
            'minutes keep two digits' => [332, '05:32'],
            'no zero hours' => [1251, '20:51'],
            'hours without a leading zero' => [3723, '1:02:03'],
        ];
    }

    #[DataProvider('durations')]
    public function test_the_duration_has_no_leading_zero_hours(int $seconds, string $shown): void
    {
        $game = $this->makeUpsetGame();
        DB::table('game_reports')->where('id', $game->game_report_id)->update(['duration' => $seconds]);

        $this->assertSame($shown, $this->fields($this->payload($game))['⏱️ Duration']);
    }

    public function test_the_description_is_the_picked_quote_and_its_unit(): void
    {
        $this->mock(UpsetQuotes::class)
            ->shouldReceive('random')
            ->andReturn(['unit' => 'Desolator', 'line' => 'It will be a silent spring.']);
        $game = $this->makeUpsetGame();

        $this->assertSame('*"It will be a silent spring."* — Desolator', $this->payload($game)['embeds'][0]['description']);
    }

    public function test_the_quote_is_picked_for_the_winners_countries_only(): void
    {
        $this->mock(UpsetQuotes::class)
            ->shouldReceive('random')
            ->once()
            ->with(['America', 'France'])
            ->andReturn(['unit' => 'Mirage Tank', 'line' => 'Surprise!']);
        $game = $this->makeUpsetGame();
        foreach (['alice' => 0, 'bob' => 2, 'carol' => 6, 'dave' => 7] as $name => $country)
        {
            $this->setCountry($game, $name, $country);
        }

        $this->payload($game);
    }

    public function test_the_quick_match_map_wins_over_another_map_with_the_same_hash(): void
    {
        $game = $this->makeUpsetGame();
        $map = $this->mapOf($game);
        $other = Map::factory()->create(['name' => 'Impostor', 'ladder_id' => $this->ladder->id, 'filename' => 'x.map']);
        DB::table('maps')->where('id', $map->id)->update(['image_hash' => 'quick-match-image']);
        DB::table('maps')->where('id', $other->id)->update(['hash' => 'shared']);
        DB::table('games')->where('id', $game->id)->update(['hash' => 'shared']);

        $payload = $this->payload($game);

        $this->assertStringEndsWith('/yr/quick-match-image.png', $payload['embeds'][0]['image']['url']);
        $this->assertNotSame('Impostor', $this->fields($payload)['🗺️ Map']);
    }

    public function test_without_a_map_the_name_is_unknown_and_there_is_no_image(): void
    {
        $game = $this->makeUpsetGame();
        DB::table('games')->where('id', $game->id)->update(['qm_map_id' => null, 'hash' => 'no-such-map']);

        $payload = $this->payload($game);

        $this->assertSame('Unknown', $this->fields($payload)['🗺️ Map']);
        $this->assertArrayNotHasKey('image', $payload['embeds'][0]);
    }

    public function test_a_map_without_an_image_hash_has_no_image(): void
    {
        $game = $this->makeUpsetGame();
        DB::table('maps')->where('id', $this->mapOf($game)->id)->update(['hash' => '', 'image_hash' => null]);

        $this->assertArrayNotHasKey('image', $this->payload($game)['embeds'][0]);
    }

    public function test_names_are_shown_literally_and_nothing_can_ping(): void
    {
        $game = $this->makeUpsetGame(['names' => ['__x`[y]', 'bob', 'carol', 'dave']]);

        $payload = $this->payload($game);

        $this->assertStringStartsWith('🟢 \_\_x\`\[y\] **+92**', $this->fields($payload)['🏆 Winners']);
        $this->assertSame(['parse' => []], $payload['allowed_mentions']);
    }

    public function test_observers_are_not_listed(): void
    {
        $game = $this->makeUpsetGame(['observers' => ['olive']]);

        $this->assertStringNotContainsString('olive', json_encode($this->payload($game)));
    }
}
