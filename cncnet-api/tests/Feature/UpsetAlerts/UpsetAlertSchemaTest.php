<?php

namespace Tests\Feature\UpsetAlerts;

use App\Models\UpsetAlert;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UpsetAlertSchemaTest extends TestCase
{
    use RefreshDatabase;
    use UpsetAlertTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUpsetLadder();
    }

    public function test_a_game_can_only_have_one_alert_row(): void
    {
        $game = $this->makeUpsetGame();
        UpsetAlert::create(['game_id' => $game->id]);

        $this->expectException(UniqueConstraintViolationException::class);

        UpsetAlert::create(['game_id' => $game->id]);
    }

    public function test_the_table_holds_only_delivery_state(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'game_id', 'discord_message_id', 'posted_at', 'message_deleted_at', 'failed_at',
            'attempts', 'next_attempt_at', 'last_error', 'created_at', 'updated_at',
        ], Schema::getColumnListing('upset_alerts'));
    }
}
