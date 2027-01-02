<?php

namespace Tests\Feature\UpsetAlerts;

use App\Services\UpsetAlerts\UpsetQuotes;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpsetQuotesTest extends TestCase
{
    private const SOVIET = [
        'Conscript', 'Apocalypse Tank', 'Kirov Airship', 'Tesla Trooper', 'Flak Trooper', 'Crazy Ivan', 'Yuri',
        'Rhino Tank',
    ];
    private const ALLIED = [
        'Prism Tank', 'Mirage Tank', 'Tanya', 'Rocketeer', 'Chrono Legionnaire', 'Grizzly Tank', 'Harrier',
    ];
    private const EVERY_COUNTRY = [
        'Libya', 'Iraq', 'Cuba', 'Russia', 'America', 'Korea', 'France', 'Germany', 'Great Britain',
    ];

    private function units(array $countries): array
    {
        return array_keys((new UpsetQuotes())->pool($countries));
    }

    public function test_soviet_winners_get_the_soviet_units_and_both_their_special_units(): void
    {
        $this->assertSame([...self::SOVIET, 'Desolator', 'Terrorist'], $this->units(['Iraq', 'Cuba']));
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
            'Libya' => ['Libya', [...self::SOVIET, 'Demolition Truck']],
            'Iraq' => ['Iraq', [...self::SOVIET, 'Desolator']],
            'Cuba' => ['Cuba', [...self::SOVIET, 'Terrorist']],
            'Russia' => ['Russia', [...self::SOVIET, 'Tesla Tank']],
            'America' => ['America', self::ALLIED],
            'Korea' => ['Korea', [...self::ALLIED, 'Black Eagle']],
            'France' => ['France', self::ALLIED],
            'Germany' => ['Germany', [...self::ALLIED, 'Tank Destroyer']],
            'Great Britain' => ['Great Britain', [...self::ALLIED, 'Sniper']],
        ];
    }

    #[DataProvider('countries')]
    public function test_a_country_gets_its_sides_units_and_its_own_special_unit(string $country, array $units): void
    {
        $this->assertSame($units, $this->units([$country]));
    }

    public function test_the_units_and_their_lines_are_the_listed_ones(): void
    {
        $this->assertEquals([
            'Conscript' => ['For the Union!', 'For Mother Russia!', 'For home country!'],
            'Apocalypse Tank' => [
                'Armageddon is here', 'The apocalypse has begun', 'They will run in fear', 'Taste your mortality',
                'It is day of judgement', 'Soviet power supreme', 'The end is at hand', 'The instrument of doom',
                'I cast a deadly shadow', 'It will soon be a wasteland', 'These will be your last moments',
                'Bringing down the hammer',
            ],
            'Kirov Airship' => [
                'Kirov reporting.', 'Bombing bays ready.', 'Target acquired', 'Closing on target.',
                'Bombardiers to your stations.',
            ],
            'Prism Tank' => ['Prism tank in order, sir.', 'Lens shifters in working condition.'],
            'Mirage Tank' => [
                'Surprise!', 'Sneak attack!', "Now you see me, soon you won't.", 'Time for an ambush!',
                'One more for the landfill!', 'Mean, green, and unseen!', 'Nobody here but us trees!',
                "Aren't the trees lovely?",
            ],
            'Desolator' => [
                'It will be a silent spring.', 'Here comes the sun!', 'Spread the doom!', 'Scorched earth!',
                'Tagged for extinction!', "Let's heat them up!", 'There goes the neighborhood!', 'Make it glow!',
                "Let's make an oasis of death!",
            ],
            'Tesla Trooper' => [
                '2,000 volts coming up.', "He's fried.", 'Let the juice flow.', 'Commencing shock therapy.',
                'Rubber shoes in motion.',
            ],
            'Flak Trooper' => ['This will be messy.', 'Clouds of death.', 'A little flak?', 'At least I have a job.'],
            'Crazy Ivan' => [
                'Happy Birthday!', 'Here, hold this.', 'I lost a bomb. Do you have it?', "Don't play with matches.",
                "It's too quiet here.",
            ],
            'Yuri' => [
                'His mind is weak.', 'There is no resistance.', 'Predictable.', 'I know your thoughts.',
                'The mind is quicker than the eye.',
            ],
            'Rhino Tank' => ['We will bury them.'],
            'Tanya' => [
                'Shake it, baby!', 'Cha-ching!', "Where's the party?", "How 'bout some action.", 'Locked and loaded.',
            ],
            'Rocketeer' => [
                "He's got no place to hide.", "They won't see us coming.", "I'll take the high road.",
                'Check out the view.',
            ],
            'Chrono Legionnaire' => ["They're history.", 'Never existed.', 'Without a trace.', 'Already there.'],
            'Grizzly Tank' => ['Outstanding!', 'High speed, low drag.', 'Commencing assault!'],
            'Harrier' => ['Like the wind.', 'Watch my six.', 'Ready to strike!'],
            'Tesla Tank' => [
                'Prepare for rolling blackout', 'No charge for extra power', 'Free hook-ups', 'I have the power',
                'Maximum power!',
            ],
            'Terrorist' => ['Adios, amigos!', "Here's a hot papaya!", 'For the republic!', 'Vamos, muchachos!'],
            'Demolition Truck' => [
                'One way trip.', 'It will be a smoking crater.', "Let's make a delivery!", "Why don't you drive?",
                'Watch out for the bumps.',
            ],
            'Sniper' => ["He's in my scope.", 'I love to camp.', 'Just get me close enough.'],
            'Tank Destroyer' => [
                'You call THAT armor?', 'Nothing left but junk', 'Demolition derby time', "Let's see who's tougher",
                "No armor's too tough",
            ],
            'Black Eagle' => ['Easy target!', "Korea's finest."],
        ], (new UpsetQuotes())->pool(self::EVERY_COUNTRY));
    }

    public function test_a_random_quote_is_a_line_of_a_unit_in_the_pool(): void
    {
        $quotes = new UpsetQuotes();
        $pool = $quotes->pool(self::EVERY_COUNTRY);

        for ($i = 0; $i < 50; $i++)
        {
            $quote = $quotes->random(self::EVERY_COUNTRY);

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
