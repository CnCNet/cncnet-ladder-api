<?php

namespace Tests\Feature\MatchReports;

use App\Models\GameObjectSchema;
use App\Models\Ladder;
use App\Models\MatchReport;
use App\Models\MatchReportMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchReportSchemaTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    public function test_migration_turns_reports_on_for_the_launch_ladders_only(): void
    {
        $schema = GameObjectSchema::factory()->create();
        foreach (['ra2', 'ra2-2v2', 'yr', 'blitz', 'blitz-2v2', 'ts', 'd2k'] as $abbreviation)
        {
            Ladder::factory()->create(['abbreviation' => $abbreviation, 'game_object_schema_id' => $schema->id]);
        }

        (require database_path('migrations/2026_12_29_000002_add_match_reports_enabled_to_ladders.php'))->up();

        $enabled = Ladder::where('match_reports_enabled', true)->pluck('abbreviation')->all();
        $this->assertEqualsCanonicalizing(['ra2', 'ra2-2v2', 'yr', 'blitz', 'blitz-2v2'], $enabled);
    }

    public function test_the_nine_tags_are_offered_in_order(): void
    {
        $this->assertSame([
            'Disconnect/Recon', '3s Game', 'Stalemate', 'Bad FPS', 'Griefing',
            'Bug Abuse', 'Chat Abuse', 'Others', 'Technical Issues',
        ], array_values(MatchReport::TAGS));
    }

    public function test_message_with_emoji_reads_back_unchanged(): void
    {
        $this->setUpMatch();
        $report = $this->makeReport($this->users['alice'], [], 'lag 😡 again', ['http://a.example/😡']);

        $message = MatchReportMessage::where('match_report_id', $report->id)->firstOrFail();

        $this->assertSame('lag 😡 again', $message->body);
        $this->assertSame(['http://a.example/😡'], $message->evidence_links);
    }

    public function test_ladder_json_does_not_contain_the_switch(): void
    {
        $this->setUpMatch();

        $this->assertArrayNotHasKey('match_reports_enabled', $this->ladder->fresh()->toArray());
        $this->assertStringNotContainsString('match_reports_enabled', $this->ladder->fresh()->toJson());
    }
}
