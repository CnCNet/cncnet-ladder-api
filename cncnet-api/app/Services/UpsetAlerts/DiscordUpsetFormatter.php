<?php

namespace App\Services\UpsetAlerts;

use App\Helpers\SiteHelper;
use App\Models\Game;
use App\Models\PlayerGameReport;
use App\Models\Stats2;
use App\Services\Discord\DiscordText;
use Illuminate\Support\Collection;

/**
 * Builds the webhook payload announcing one upset.
 */
class DiscordUpsetFormatter
{
    private const FIELD_LIMIT = 1024;
    private const GOLD = 0xFFD700;

    /** By country name. Stats2::getCountryById() gives "um" for America, so it is no use here. */
    private const FLAGS = [
        'America' => '🇺🇸',
        'Korea' => '🇰🇷',
        'France' => '🇫🇷',
        'Germany' => '🇩🇪',
        'Great Britain' => '🇬🇧',
        'Libya' => '🇱🇾',
        'Iraq' => '🇮🇶',
        'Cuba' => '🇨🇺',
        'Russia' => '🇷🇺',
    ];

    public function __construct(private UpsetQuotes $quotes) {}

    /** @param array{winners: Collection, losers: Collection} $teams */
    public function payload(Game $game, array $teams): array
    {
        $history = $game->ladderHistory;
        $map = $game->qmMap?->map ?? $game->map;
        $mapName = $game->qmMap?->description ?: $map?->name;

        $quote = $this->quotes->random($teams['winners']->map(fn ($row) => $this->country($row))->all());
        $seconds = $game->report->duration;

        $embed = [
            'title' => '🚨 UPSET Alert!',
            'url' => route('ladder.game', [$history->short, $history->ladder->abbreviation, $game->id]),
            'color' => self::GOLD,
            'description' => "*\"{$quote['line']}\"* — {$quote['unit']}",
            'fields' => [
                $this->field('🏆 Winners', $this->team($teams['winners'], '🟢'), true),
                $this->field('💀 Losers', $this->team($teams['losers'], '🔴'), true),
                $this->field('🗺️ Map', DiscordText::escape((string) $mapName) ?: 'Unknown', false),
                $this->field('⏱️ Duration', gmdate($seconds < 3600 ? 'i:s' : 'G:i:s', $seconds), true),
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

    private function team(Collection $players, string $marker): string
    {
        return $players->map(function ($row) use ($marker)
        {
            $name = DiscordText::escape($row->player?->username ?? 'Unknown');
            $country = $this->country($row);
            if ($country !== '')
            {
                $flag = self::FLAGS[$country] ?? null;
                $country = ' (' . ($flag ? "{$flag} " : '') . "{$country})";
            }

            return "{$marker} {$name}{$country}" . sprintf(' **%+d**', $row->points);
        })->implode("\n");
    }

    /** Empty when the player has no stats or the country ID is unknown. */
    private function country(PlayerGameReport $row): string
    {
        return Stats2::getCountryNameById($row->stats?->cty);
    }

    private function field(string $name, string $value, bool $inline): array
    {
        return ['name' => $name, 'value' => DiscordText::cut($value, self::FIELD_LIMIT), 'inline' => $inline];
    }
}
