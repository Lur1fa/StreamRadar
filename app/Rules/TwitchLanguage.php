<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** One language code Twitch accepts (Twitch::LANGUAGES). */
class TwitchLanguage implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (TwitchLanguageList::unknown([$value]) !== []) {
            $fail('Twitch does not accept: '.(is_scalar($value) ? $value : 'invalid'));
        }
    }
}
