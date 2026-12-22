<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The keywords or tags of a filter, as a list or as a JSON list. Every sync
 * reads these lists, and one entry that is not a text would make it fail.
 */
class TextList implements ValidationRule
{
    private const MAX_ITEMS = 200;

    private const MAX_LENGTH = 100;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $texts = is_string($value) ? json_decode($value, true) : $value;

        if (! is_array($texts) || ! array_is_list($texts) || array_filter($texts, fn ($text) => ! is_string($text)) !== []) {
            $fail('The :attribute must be a list of texts.');
        } elseif (count($texts) > self::MAX_ITEMS) {
            $fail('The :attribute may have at most '.self::MAX_ITEMS.' entries.');
        } elseif (array_filter($texts, fn (string $text) => mb_strlen($text) > self::MAX_LENGTH) !== []) {
            $fail('Each entry of the :attribute may have at most '.self::MAX_LENGTH.' characters.');
        }
    }
}
