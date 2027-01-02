<?php

namespace App\Services\UpsetAlerts;

/**
 * The Red Alert 2 lines shown on an upset, picked from the units the winners could build.
 */
class UpsetQuotes
{
    /** Country names as returned by Stats2::getCountryNameById(). */
    private const SIDE_COUNTRIES = [
        'Soviet' => ['Libya', 'Iraq', 'Cuba', 'Russia'],
        'Allied' => ['America', 'Korea', 'France', 'Germany', 'Great Britain'],
    ];

    private const SIDE_UNITS = [
        'Soviet' => [
            'Conscript' => [
                'For the Union!',
                'For Mother Russia!',
                'For home country!',
            ],
            'Apocalypse Tank' => [
                'Armageddon is here',
                'The apocalypse has begun',
                'They will run in fear',
                'Taste your mortality',
                'It is day of judgement',
                'Soviet power supreme',
                'The end is at hand',
                'The instrument of doom',
                'I cast a deadly shadow',
                'It will soon be a wasteland',
                'These will be your last moments',
                'Bringing down the hammer',
            ],
            'Kirov Airship' => [
                'Kirov reporting.',
                'Bombing bays ready.',
                'Target acquired',
                'Closing on target.',
                'Bombardiers to your stations.',
            ],
            'Tesla Trooper' => [
                '2,000 volts coming up.',
                "He's fried.",
                'Let the juice flow.',
                'Commencing shock therapy.',
                'Rubber shoes in motion.',
            ],
            'Flak Trooper' => [
                'This will be messy.',
                'Clouds of death.',
                'A little flak?',
                'At least I have a job.',
            ],
            'Crazy Ivan' => [
                'Happy Birthday!',
                'Here, hold this.',
                'I lost a bomb. Do you have it?',
                "Don't play with matches.",
                "It's too quiet here.",
            ],
            'Yuri' => [
                'His mind is weak.',
                'There is no resistance.',
                'Predictable.',
                'I know your thoughts.',
                'The mind is quicker than the eye.',
            ],
            'Rhino Tank' => [
                'We will bury them.',
            ],
        ],
        'Allied' => [
            'Prism Tank' => [
                'Prism tank in order, sir.',
                'Lens shifters in working condition.',
            ],
            'Mirage Tank' => [
                'Surprise!',
                'Sneak attack!',
                "Now you see me, soon you won't.",
                'Time for an ambush!',
                'One more for the landfill!',
                'Mean, green, and unseen!',
                'Nobody here but us trees!',
                "Aren't the trees lovely?",
            ],
            'Tanya' => [
                'Shake it, baby!',
                'Cha-ching!',
                "Where's the party?",
                "How 'bout some action.",
                'Locked and loaded.',
            ],
            'Rocketeer' => [
                "He's got no place to hide.",
                "They won't see us coming.",
                "I'll take the high road.",
                'Check out the view.',
            ],
            'Chrono Legionnaire' => [
                "They're history.",
                'Never existed.',
                'Without a trace.',
                'Already there.',
            ],
            'Grizzly Tank' => [
                'Outstanding!',
                'High speed, low drag.',
                'Commencing assault!',
            ],
            'Harrier' => [
                'Like the wind.',
                'Watch my six.',
                'Ready to strike!',
            ],
        ],
    ];

    /** The unit only that country can build. */
    private const COUNTRY_UNITS = [
        'Iraq' => [
            'Desolator' => [
                'It will be a silent spring.',
                'Here comes the sun!',
                'Spread the doom!',
                'Scorched earth!',
                'Tagged for extinction!',
                "Let's heat them up!",
                'There goes the neighborhood!',
                'Make it glow!',
                "Let's make an oasis of death!",
            ],
        ],
        'Russia' => [
            'Tesla Tank' => [
                'Prepare for rolling blackout',
                'No charge for extra power',
                'Free hook-ups',
                'I have the power',
                'Maximum power!',
            ],
        ],
        'Cuba' => [
            'Terrorist' => [
                'Adios, amigos!',
                "Here's a hot papaya!",
                'For the republic!',
                'Vamos, muchachos!',
            ],
        ],
        'Libya' => [
            'Demolition Truck' => [
                'One way trip.',
                'It will be a smoking crater.',
                "Let's make a delivery!",
                "Why don't you drive?",
                'Watch out for the bumps.',
            ],
        ],
        'Great Britain' => [
            'Sniper' => [
                "He's in my scope.",
                'I love to camp.',
                'Just get me close enough.',
            ],
        ],
        'Germany' => [
            'Tank Destroyer' => [
                'You call THAT armor?',
                'Nothing left but junk',
                'Demolition derby time',
                "Let's see who's tougher",
                "No armor's too tough",
            ],
        ],
        'Korea' => [
            'Black Eagle' => [
                'Easy target!',
                "Korea's finest.",
            ],
        ],
    ];

    /**
     * Every unit that may be quoted for these winners, each listed once.
     * Without a known side among them, the units of both sides.
     *
     * @param string[] $countries
     * @return array<string, string[]> lines by unit name
     */
    public function pool(array $countries): array
    {
        $pool = [];
        foreach (self::SIDE_COUNTRIES as $side => $sideCountries)
        {
            if (array_intersect($countries, $sideCountries))
            {
                $pool += self::SIDE_UNITS[$side];
            }
        }

        if (!$pool)
        {
            return array_merge(...array_values(self::SIDE_UNITS));
        }

        foreach ($countries as $country)
        {
            $pool += self::COUNTRY_UNITS[$country] ?? [];
        }

        return $pool;
    }

    /**
     * A unit first and then one of its lines, so a unit with many lines is no likelier than another.
     *
     * @param string[] $countries
     * @return array{unit: string, line: string}
     */
    public function random(array $countries): array
    {
        $pool = $this->pool($countries);
        $unit = array_rand($pool);

        return ['unit' => $unit, 'line' => $pool[$unit][array_rand($pool[$unit])]];
    }
}
