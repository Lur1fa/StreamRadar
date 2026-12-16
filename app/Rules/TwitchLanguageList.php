<?php

namespace App\Rules;

use App\Support\Twitch;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A JSON list of language codes Twitch accepts (Twitch::LANGUAGES). */
class TwitchLanguageList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $codes = is_string($value) ? json_decode($value, true) : null;

        if (! is_array($codes) || ! array_is_list($codes) || self::unknown($codes) !== []) {
            $fail('The :attribute must be a list of language codes Twitch accepts.');
        }
    }

    /**
     * The entries that are not a language code Twitch accepts.
     *
     * @param  array<int, mixed>  $codes
     * @return array<int, mixed>
     */
    public static function unknown(array $codes): array
    {
        return array_values(array_filter($codes, fn ($code) => ! is_string($code) || ! in_array(strtolower($code), Twitch::LANGUAGES, true)));
    }
}
