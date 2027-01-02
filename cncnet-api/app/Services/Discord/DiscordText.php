<?php

namespace App\Services\Discord;

/**
 * Makes user text safe to put in a Discord message.
 */
class DiscordText
{
    /** Cuts escaped text without leaving a lone backslash at the end. */
    public static function cut(string $escaped, int $limit): string
    {
        if (mb_strlen($escaped) <= $limit)
        {
            return $escaped;
        }

        $cut = mb_substr($escaped, 0, $limit);
        $trailing = strlen($cut) - strlen(rtrim($cut, '\\'));

        return $trailing % 2 ? substr($cut, 0, -1) : $cut;
    }

    public static function plain(string $text): string
    {
        return preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', str_replace("\t", ' ', $text));
    }

    /**
     * Makes user text show literally. Links are left alone so they still work; a link ends at a
     * bracket, so it cannot carry a masked link with it.
     */
    public static function escape(string $text): string
    {
        $parts = preg_split('~(https?://[^\s\[\]<>`|*]+)~i', self::plain($text), -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $i => $part)
        {
            // Odd parts are the captured links.
            if ($i % 2 === 0)
            {
                $part = preg_replace('/[\\\\*_~`|<>\[\]#+\-]/', '\\\\$0', $part);
                // "1." would start a numbered list.
                $parts[$i] = preg_replace('/^(\s*\d+)\./m', '$1\\.', $part);
            }
        }

        return implode('', $parts);
    }
}
