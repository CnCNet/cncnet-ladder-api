<?php

namespace Tests\Feature\UpsetAlerts;

use App\Services\UpsetAlerts\UpsetQuotes;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpsetQuotesTest extends TestCase
{
    private const SOVIET = ['Conscript', 'Apocalypse Tank', 'Kirov Airship'];
    private const ALLIED = ['Prism Tank', 'Mirage Tank'];

    private function units(array $countries): array
    {
        return array_keys((new UpsetQuotes())->pool($countries));
    }

    public function test_soviet_winners_with_iraq_get_the_soviet_units_and_the_desolator(): void
    {
        $this->assertSame([...self::SOVIET, 'Desolator'], $this->units(['Iraq', 'Cuba']));
    }

    public function test_winners_on_different_sides_get_the_units_of_both(): void
    {
        $this->assertSame([...self::SOVIET, ...self::ALLIED, 'Desolator'], $this->units(['Iraq', 'America']));
    }

    public function test_a_country_shared_by_both_winners_adds_each_unit_once(): void
    {
        $this->assertSame([...self::SOVIET, 'Desolator'], $this->units(['Iraq', 'Iraq']));
    }

    public static function countries(): array
    {
        return [
            'Libya' => ['Libya', self::SOVIET],
            'Iraq' => ['Iraq', [...self::SOVIET, 'Desolator']],
            'Cuba' => ['Cuba', self::SOVIET],
            'Russia' => ['Russia', self::SOVIET],
            'America' => ['America', self::ALLIED],
            'Korea' => ['Korea', self::ALLIED],
            'France' => ['France', self::ALLIED],
            'Germany' => ['Germany', self::ALLIED],
            'Great Britain' => ['Great Britain', self::ALLIED],
        ];
    }

    #[DataProvider('countries')]
    public function test_a_country_gets_the_units_of_its_own_side(string $country, array $units): void
    {
        $this->assertSame($units, $this->units([$country]));
    }

    public function test_the_units_and_their_lines_are_the_listed_ones(): void
    {
        $this->assertSame([
            'Conscript' => ['For the Union!', 'For Mother Russia!', 'For home country!'],
            'Apocalypse Tank' => [
                'Armageddon is here', 'The apocalypse has begun', 'They will run in fear', 'Taste your mortality',
                'It is day of judgement', 'Soviet power supreme', 'The end is at hand',
            ],
            'Kirov Airship' => ['Kirov reporting.', 'Bombing bays ready.', 'Target acquired'],
            'Prism Tank' => ['Prism tank in order, sir.', 'Lens shifters in working condition.'],
            'Mirage Tank' => [
                'Surprise!', 'Sneak attack!', "Now you see me, soon you won't.", 'Time for an ambush!',
                'One more for the landfill!',
            ],
            'Desolator' => [
                'It will be a silent spring.', 'Here comes the sun!', 'Spread the doom!', 'Scorched earth!',
                'Tagged for extinction!', "Let's heat them up!", 'There goes the neighborhood!', 'Make it glow!',
                "Let's make an oasis of death!",
            ],
        ], (new UpsetQuotes())->pool(['Iraq', 'America']));
    }

    public function test_a_random_quote_is_a_line_of_a_unit_in_the_pool(): void
    {
        $quotes = new UpsetQuotes();
        $pool = $quotes->pool(['Iraq', 'America']);

        for ($i = 0; $i < 50; $i++)
        {
            $quote = $quotes->random(['Iraq', 'America']);

            $this->assertArrayHasKey($quote['unit'], $pool);
            $this->assertContains($quote['line'], $pool[$quote['unit']]);
        }
    }

    public function test_without_a_known_side_the_units_of_both_sides_are_used(): void
    {
        foreach ([[], ['', ''], ['Yuri', 'Yuri'], ['Atlantis', '']] as $countries)
        {
            $this->assertSame([...self::SOVIET, ...self::ALLIED], $this->units($countries));
        }
    }

    public function test_an_unknown_country_does_not_widen_the_known_winners_side(): void
    {
        $this->assertSame(self::ALLIED, $this->units(['America', '']));
    }
}
