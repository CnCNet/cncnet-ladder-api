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
            ],
            'Kirov Airship' => [
                'Kirov reporting.',
                'Bombing bays ready.',
                'Target acquired',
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
