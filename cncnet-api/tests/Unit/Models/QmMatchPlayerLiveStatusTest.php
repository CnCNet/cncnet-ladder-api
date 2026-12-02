<?php

namespace Tests\Unit\Models;

use App\Models\QmMatchPlayer;
use PHPUnit\Framework\TestCase;

class QmMatchPlayerLiveStatusTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DataProvider('combinations')]
    public function test_is_live_at_start_is_true_when_either_marker_is_set(bool $twitch, bool $youtube, bool $expected): void
    {
        $row = new QmMatchPlayer();
        $row->twitch_live_at_start = $twitch;
        $row->youtube_live_at_start = $youtube;

        $this->assertSame($expected, $row->isLiveAtStart());
    }

    public static function combinations(): array
    {
        return [
            'twitch only' => [true, false, true],
            'youtube only' => [false, true, true],
            'both' => [true, true, true],
            'neither' => [false, false, false],
        ];
    }
}
