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
            $fail('Twitch has no language "'.(is_scalar($value) ? $value : 'invalid').'". Use a code such as en or de.');
        }
    }
}
