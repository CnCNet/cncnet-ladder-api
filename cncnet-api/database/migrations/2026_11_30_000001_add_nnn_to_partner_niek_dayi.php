<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds nnn (user #6518, alias Nski) to the "partner_niek_dayi" group of the RA2 2v2
 * Holiday Championship, so wins partnered with nnn count toward "The Dayi of the Nikoz"
 * in environments where the event is already seeded. Safe to run when the event or
 * user is missing, and when the row already exists.
 */
return new class extends Migration
{
    // Self-contained constants: a migration must not change meaning if the seeder changes later.
    private const SLUG = 'ra2-2v2-holiday-2026';
    private const GROUP = 'partner_niek_dayi';
    private const USER_ID = 6518; // nnn (alias Nski)

    public function up(): void
    {
        $eventId = DB::table('ladder_events')->where('slug', self::SLUG)->value('id');
        if ($eventId === null)
        {
            return;
        }

        if (!DB::table('users')->where('id', self::USER_ID)->exists())
        {
            return;
        }

        $exists = DB::table('ladder_event_group_members')
            ->where('ladder_event_id', $eventId)
            ->where('group_key', self::GROUP)
            ->where('user_id', self::USER_ID)
            ->exists();
        if ($exists)
        {
            return;
        }

        DB::table('ladder_event_group_members')->insert([
            'ladder_event_id' => $eventId,
            'group_key' => self::GROUP,
            'user_id' => self::USER_ID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $eventId = DB::table('ladder_events')->where('slug', self::SLUG)->value('id');
        if ($eventId === null)
        {
            return;
        }

        DB::table('ladder_event_group_members')
            ->where('ladder_event_id', $eventId)
            ->where('group_key', self::GROUP)
            ->where('user_id', self::USER_ID)
            ->delete();
    }
};
