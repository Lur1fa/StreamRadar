<?php

namespace App\Rules;

use App\Support\Twitch;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A channel as a person types it: a login, @login or a twitch.tv address (Twitch::loginFrom). */
class TwitchChannel implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(Twitch::LOGIN_PATTERN, Twitch::loginFrom($value)) !== 1) {
            $fail(is_string($value) ? "“{$value}” is not a Twitch channel name." : 'Enter a Twitch channel name.');
        }
    }
}
