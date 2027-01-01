<?php

namespace App\Services\UpsetAlerts;

use App\Helpers\SiteHelper;
use App\Models\Game;
use App\Models\Stats2;
use App\Services\Discord\DiscordText;
use Illuminate\Support\Collection;

/**
 * Builds the webhook payload announcing one upset.
 */
class DiscordUpsetFormatter
{
    private const FIELD_LIMIT = 1024;

    /** @param array{winners: Collection, losers: Collection} $teams */
    public function payload(Game $game, array $teams): array
    {
        $history = $game->ladderHistory;
        $map = $game->qmMap?->map ?? $game->map;
        $mapName = $game->qmMap?->description ?: $map?->name;

        $embed = [
            'title' => '2v2 upset',
            'url' => route('ladder.game', [$history->short, $history->ladder->abbreviation, $game->id]),
            'fields' => [
                $this->field('Winners', $this->team($teams['winners']), true),
                $this->field('Losers', $this->team($teams['losers']), true),
                $this->field('Map', DiscordText::escape((string) $mapName) ?: 'Unknown', false),
                $this->field('Duration', gmdate('H:i:s', $game->report->duration), true),
            ],
        ];

        $image = SiteHelper::getMapPreviewUrl($history, $map, $map?->hash);
        if ($image !== '')
        {
            $embed['image'] = ['url' => $image];
        }

        // Nothing may ping anyone, whatever the names say.
        return ['allowed_mentions' => ['parse' => []], 'embeds' => [$embed]];
    }

    private function team(Collection $players): string
    {
        return $players->map(function ($row)
        {
            $name = DiscordText::escape($row->player?->username ?? 'Unknown');
            $country = Stats2::getCountryNameById($row->stats?->cty);

            return $name . ($country !== '' ? " ({$country})" : '') . sprintf(' **%+d**', $row->points);
        })->implode("\n");
    }

    private function field(string $name, string $value, bool $inline): array
    {
        return ['name' => $name, 'value' => DiscordText::cut($value, self::FIELD_LIMIT), 'inline' => $inline];
    }
}
