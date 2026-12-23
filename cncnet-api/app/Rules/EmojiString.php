<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Up to $max emojis: counted as grapheme clusters (so a ZWJ sequence like 👨‍👩‍👧 is one),
 * with no letters, digits, whitespace or angle brackets.
 */
class EmojiString implements ValidationRule
{
    public function __construct(private int $max)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value))
        {
            $fail("Pick up to {$this->max} emojis.");
            return;
        }

        $length = grapheme_strlen($value);

        if ($length === false || $length === null || $length > $this->max || preg_match('/[\p{L}\p{N}\s<>]/u', $value))
        {
            $fail("Pick up to {$this->max} emojis.");
        }
    }
}
