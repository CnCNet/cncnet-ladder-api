<?php

namespace Tests\Unit\Models;

use App\Models\Ladder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LadderNicknameMaxLengthTest extends TestCase
{
    public function test_gamemd_ladder_allows_19_characters(): void
    {
        $this->assertSame(19, (new Ladder(['game' => 'yr']))->nicknameMaxLength());
    }

    #[DataProvider('otherGames')]
    public function test_other_ladders_allow_11_characters(?string $game): void
    {
        $this->assertSame(11, (new Ladder(['game' => $game]))->nicknameMaxLength());
    }

    public static function otherGames(): array
    {
        return [
            'red alert' => ['ra'],
            'tiberian sun' => ['ts'],
            'dune 2000' => ['d2k'],
            'no game' => [null],
        ];
    }
}
