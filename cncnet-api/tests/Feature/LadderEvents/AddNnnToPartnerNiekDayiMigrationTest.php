<?php

namespace Tests\Feature\LadderEvents;

use App\Models\GameObjectSchema;
use App\Models\Ladder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AddNnnToPartnerNiekDayiMigrationTest extends TestCase
{
    use RefreshDatabase;
    use EventFixtures;

    private const NNN = 6518;

    private function migration(): object
    {
        return require database_path('migrations/2026_11_30_000001_add_nnn_to_partner_niek_dayi.php');
    }

    private function memberIds(string $group = 'partner_niek_dayi'): array
    {
        $ids = DB::table('ladder_event_group_members')->where('group_key', $group)->pluck('user_id')->map(fn ($i) => (int) $i)->all();
        sort($ids);
        return $ids;
    }

    private function seedNiekAndDayi(): void
    {
        $this->makeUser('Niek', ['id' => 14579, 'group' => 'partner_niek_dayi']);
        $this->makeUser('Dayi', ['id' => 71425, 'group' => 'partner_niek_dayi']);
    }

    public function test_up_adds_nnn_to_existing_event_group(): void
    {
        $this->setUpEvent();
        $this->seedNiekAndDayi();
        $this->makeUser('ovk1gee', ['id' => self::NNN, 'alias' => 'Nski']);

        $this->migration()->up();

        $this->assertSame([self::NNN, 14579, 71425], $this->memberIds());
    }

    public function test_up_without_event_is_noop(): void
    {
        $this->setUpEvent();
        $this->makeUser('ovk1gee', ['id' => self::NNN]);
        $this->event->delete();

        $this->migration()->up();

        $this->assertSame(0, DB::table('ladder_event_group_members')->count());
    }

    public function test_up_without_user_skips_insert(): void
    {
        $this->setUpEvent();
        $this->seedNiekAndDayi();

        $this->migration()->up();

        $this->assertSame([14579, 71425], $this->memberIds());
    }

    public function test_up_does_not_duplicate_existing_row(): void
    {
        $this->setUpEvent();
        $nnn = $this->makeUser('ovk1gee', ['id' => self::NNN]);
        $this->addToGroup('partner_niek_dayi', $nnn);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame([self::NNN], $this->memberIds());
    }

    public function test_down_removes_only_nnn_partner_row(): void
    {
        $this->setUpEvent();
        $this->seedNiekAndDayi();
        $nnn = $this->makeUser('ovk1gee', ['id' => self::NNN]);
        $this->migration()->up();
        $this->addToGroup('s_class', $nnn);

        $this->migration()->down();

        $this->assertSame([14579, 71425], $this->memberIds());
        $this->assertSame([self::NNN], $this->memberIds('s_class'));
    }

    public function test_down_without_event_is_noop(): void
    {
        $this->migration()->down();

        $this->assertSame(0, DB::table('ladder_event_group_members')->count());
    }
}
