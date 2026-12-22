<?php

namespace App\Rules;

use App\Support\TitleWords;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** The title words of a filter, as a list or as a JSON list. Every sync reads these lists. */
class TitleWordList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $words = is_string($value) ? json_decode($value, true) : $value;

        if (! is_array($words) || ! array_is_list($words)) {
            $fail('The :attribute must be a list of texts.');

            return;
        }
        if (count($words) > TitleWords::MAX_ENTRIES) {
            $fail('The :attribute may have at most '.TitleWords::MAX_ENTRIES.' entries.');

            return;
        }
        foreach ($words as $word) {
            if ($problem = TitleWords::problem($word)) {
                $fail($problem);

                return;
            }
        }
    }
}
