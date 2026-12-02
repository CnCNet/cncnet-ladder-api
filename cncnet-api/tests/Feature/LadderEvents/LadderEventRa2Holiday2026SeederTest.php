<?php

namespace Tests\Feature\LadderEvents;

use App\Models\LadderEvent;
use Database\Seeders\LadderEventRa2Holiday2026Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LadderEventRa2Holiday2026SeederTest extends TestCase
{
    use RefreshDatabase;
    use EventFixtures;

    public function test_partner_niek_dayi_group_lists_niek_dayi_and_nnn(): void
    {
        $this->assertSame([14579, 71425, 6518], LadderEventRa2Holiday2026Seeder::GROUPS['partner_niek_dayi']);
    }

    public function test_seeder_adds_all_three_partner_niek_dayi_members_once(): void
    {
        $this->setUpEvent();
        $this->event->delete();
        $this->makeUser('Niek', ['id' => 14579]);
        $this->makeUser('Dayi', ['id' => 71425]);
        $this->makeUser('ovk1gee', ['id' => 6518]);

        $this->seed(LadderEventRa2Holiday2026Seeder::class);
        $this->seed(LadderEventRa2Holiday2026Seeder::class);

        $event = LadderEvent::where('slug', self::SLUG)->firstOrFail();
        $ids = DB::table('ladder_event_group_members')
            ->where('ladder_event_id', $event->id)
            ->where('group_key', 'partner_niek_dayi')
            ->pluck('user_id')->map(fn ($i) => (int) $i)->all();
        sort($ids);
        $this->assertSame([6518, 14579, 71425], $ids);
    }
}
