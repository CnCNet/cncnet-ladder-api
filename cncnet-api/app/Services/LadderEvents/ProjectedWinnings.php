<?php

namespace App\Services\LadderEvents;

/**
 * "Projected winnings" tab: what each player would win if the event ended now.
 *
 * Built from an event payload (computed or frozen), so it shows exactly what the
 * standings table and award cards show:
 * - standings: each paid place goes to the player in it, listed as an "Overall standings" award;
 * - computed awards: each paid place goes to the card entry in it; an organiser override
 *   takes the 1st-place prize, lower places stay with the computed ranking;
 * - manual awards: the entered winner takes the prize, otherwise nobody does yet;
 * - awards whose window hasn't started pay nobody yet.
 * Players tied on a place share the prizes of the places they span equally (two players
 * tied 1st on a $50 / $40 award get $45 each), so the projections never exceed the pool.
 */
class ProjectedWinnings
{
    /**
     * @return array{
     *     rows: list<array{user_key: int, name: string, url: ?string, awards: list<array>, total: float|int}>,
     *     projected: float|int, players: int, open: float|int, open_prizes: int, pool: int
     * }
     */
    public static function fromPayload(array $payload, LadderEventDefinition $def): array
    {
        $people = [];
        $covered = 0;   // prize places that someone is projected to win

        $person = function (array $e) use (&$people) {
            $key = $e['user_key'];
            if (!isset($people[$key]))
            {
                $people[$key] = ['user_key' => $key, 'name' => $e['name'], 'url' => $e['url'] ?? null,
                    'awards' => []];
            }
            elseif ($people[$key]['url'] === null && !empty($e['url']))
            {
                $people[$key]['url'] = $e['url'];
            }
            return $key;
        };

        // Standings
        $standingsPrizes = $def->standingsAward()?->prizes ?? [];
        foreach (self::shares($payload['standings'] ?? [], $standingsPrizes, $covered) as [$e, $amount])
        {
            $key = $person($e);
            $standingsCard = ['key' => 'standings', 'title' => 'Overall standings', 'prizes' => $standingsPrizes];
            $people[$key]['awards'][] = self::chip($standingsCard, $e['place'], $e['tied'], $amount);
        }

        // Award cards
        foreach ($payload['awards'] ?? [] as $card)
        {
            if (($card['status'] ?? null) === 'upcoming')
            {
                continue;
            }
            $prizes = $card['prizes'] ?? [];
            $result = $card['result'] ?? null;
            $entries = $card['entries'] ?? [];

            if ($result !== null && $prizes)
            {
                // Organiser decision takes 1st; for computed awards the ranking keeps places 2+
                $key = $person($result + ['url' => self::urlFor($result['user_key'], $payload)]);
                $people[$key]['awards'][] = self::chip($card, 1, false, $prizes[0]);
                $covered++;
                $entries = array_values(array_filter($entries, fn ($e) => $e['place'] > 1));
                $prizes[0] = null;
            }
            elseif ($card['type'] === AwardDefinition::TYPE_MANUAL)
            {
                continue;
            }

            foreach (self::shares($entries, $prizes, $covered) as [$e, $amount])
            {
                $key = $person($e);
                $people[$key]['awards'][] = self::chip($card, $e['place'], $e['tied'], $amount);
            }
        }

        $rows = [];
        foreach ($people as $p)
        {
            usort($p['awards'], fn ($a, $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['title'], $b['title']));
            $p['total'] = array_sum(array_column($p['awards'], 'amount'));
            $rows[] = $p;
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total'] ?: strcasecmp($a['name'], $b['name']));

        $pool = 0;
        $prizePlaces = 0;
        foreach ($def->awards as $award)
        {
            $pool += $award->prizeTotal();
            $prizePlaces += count($award->prizes);
        }
        $projected = array_sum(array_column($rows, 'total'));

        return [
            'rows' => $rows,
            'projected' => $projected,
            'players' => count($rows),
            'open' => max(0, $pool - $projected),
            'open_prizes' => max(0, $prizePlaces - $covered),
            'pool' => $pool,
        ];
    }

    /**
     * Pair each ranked entry in a paid place with its share of the prize money.
     * A tie group at place p of size k shares the prizes of places p .. p+k-1.
     *
     * @param list<array> $entries ranked, with place and tied
     * @param array<int, int|null> $prizes index 0 = 1st place; null = already paid out
     * @return list<array{0: array, 1: float|int}>
     */
    private static function shares(array $entries, array $prizes, int &$covered): array
    {
        $groups = [];
        foreach ($entries as $e)
        {
            $groups[$e['place']][] = $e;
        }

        $out = [];
        foreach ($groups as $place => $members)
        {
            $span = array_slice($prizes, $place - 1, count($members));
            $paid = array_filter($span, fn ($p) => $p !== null);
            if (!$paid)
            {
                continue;
            }
            $covered += count($paid);
            $share = array_sum($paid) / count($members);
            $share = $share == (int) $share ? (int) $share : round($share, 2);
            foreach ($members as $e)
            {
                $out[] = [$e, $share];
            }
        }
        return $out;
    }

    private static function chip(array $card, int $place, bool $tied, float|int $amount): array
    {
        return [
            'key' => $card['key'],
            'title' => $card['title'],
            'place' => count($card['prizes'] ?? []) > 1 ? $place : null,   // only worth saying when 2nd+ pay too
            'tied' => $tied,
            'amount' => $amount,
        ];
    }

    private static function urlFor(int|string $userKey, array $payload): ?string
    {
        foreach ($payload['standings'] ?? [] as $row)
        {
            if ($row['user_key'] == $userKey && !empty($row['url']))
            {
                return $row['url'];
            }
        }
        foreach ($payload['awards'] ?? [] as $card)
        {
            foreach ($card['entries'] ?? [] as $e)
            {
                if ($e['user_key'] == $userKey && !empty($e['url']))
                {
                    return $e['url'];
                }
            }
        }
        return null;
    }
}
