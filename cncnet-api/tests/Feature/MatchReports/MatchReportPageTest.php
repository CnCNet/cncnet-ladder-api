<?php

namespace Tests\Feature\MatchReports;

use App\Models\Ladder;
use App\Models\MatchReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MatchReportPageTest extends TestCase
{
    use RefreshDatabase;
    use MatchReportTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpMatch();
    }

    private function page(?User $user = null): string
    {
        if ($user !== null)
        {
            $this->actingAs($user);
        }

        return $this->get("/ladder/{$this->history->short}/tl/games/{$this->game->id}")->assertOk()->getContent();
    }

    public function test_the_control_is_on_the_page_only_when_reports_are_on(): void
    {
        $this->assertStringContainsString('id="matchReport"', $this->page());

        $this->setSwitch(false);
        $this->assertStringNotContainsString('id="matchReport"', $this->page());
    }

    public function test_a_clan_ladder_has_no_report_control(): void
    {
        DB::table('ladders')->where('id', $this->ladder->id)->update(['ladder_type' => Ladder::CLAN_MATCH]);

        $html = $this->page($this->makeMod('mod'));

        $this->assertStringNotContainsString('id="matchReport"', $html);
        $this->assertStringNotContainsString('id="matchReportModeration"', $html);
    }

    public function test_the_dialog_has_the_tags_the_moderator_note_and_the_griefing_pointer(): void
    {
        $html = $this->page();

        preg_match('/<select id="matchReportTag".*?<\/select>/s', $html, $select);
        preg_match_all('/<option value="[a-z_]+">([^<]+)<\/option>/', $select[0], $options);
        $this->assertSame(array_values(MatchReport::TAGS), array_map('html_entity_decode', $options[1]));
        $this->assertStringContainsString('Ladder moderators can still see who you are.', $html);
        $this->assertStringContainsString('#ra2yr-ladder-info', $html);
        $this->assertMatchesRegularExpression('/<option value="" selected disabled>Choose a player<\/option>/', $html);
        $this->assertStringContainsString('Not applicable', $html);
    }

    public function test_the_page_html_holds_no_report_data_even_for_a_mod(): void
    {
        $carol = $this->makeUser('carol');
        DB::table('users')->where('id', $carol->id)->update(['alias' => 'CarolAlias']);
        $this->makeReport($carol, ['is_anonymous' => true], 'secret complaint');

        $html = $this->page($this->makeMod('mod'));

        $this->assertStringContainsString('id="matchReportModeration"', $html);
        $this->assertStringNotContainsString('secret complaint', $html);
        $this->assertStringNotContainsString('CarolAlias', $html);
        $this->assertStringNotContainsString('Add message', $html);
    }
}
