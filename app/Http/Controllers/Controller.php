<?php

namespace App\Http\Controllers;

use App\Support\Twitch;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * A query parameter that picks one of a fixed set; the default when it is missing or not one of them.
     *
     * @param  array<int, string>  $allowed
     */
    protected static function option(Request $request, string $key, array $allowed, ?string $default): ?string
    {
        $value = $request->query($key);

        return in_array($value, $allowed, true) ? $value : $default;
    }

    /** A query parameter with free text, trimmed and cut at $max characters; null when it is missing or blank. */
    protected static function text(Request $request, string $key, int $max): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }

    /** @return list<string> the languages in the query string that Twitch can filter by */
    protected static function languages(Request $request): array
    {
        return array_values(array_intersect(Twitch::languageCodes($request->query('languages')), Twitch::LANGUAGES));
    }

    /** The tag in the query string. One longer than Twitch allows matches nothing, so it is left out, not cut. */
    protected static function tag(Request $request): ?string
    {
        $tag = self::text($request, 'tag', 51);

        return mb_strlen((string) $tag) <= 50 ? $tag : null;
    }

    /** Where the next page of a list starts. */
    protected static function cursor(Request $request): string
    {
        return $request->validate(['cursor' => ['required', 'string', 'max:2000']])['cursor'];
    }
}
