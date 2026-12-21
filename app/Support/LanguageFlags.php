<?php

namespace App\Support;

/**
 * Flags for languages spoken in several countries. The first country is the default.
 */
final class LanguageFlags
{
    public const CHOICES = [
        'en' => ['gb', 'us', 'ca', 'au', 'ie', 'nz'],
        'es' => ['es', 'mx', 'ar', 'co', 'cl'],
        'pt' => ['br', 'pt'],
        'fr' => ['fr', 'ca', 'be', 'ch'],
        'de' => ['de', 'at', 'ch'],
        'ar' => ['sa', 'eg', 'ae', 'ma'],
        'zh' => ['cn', 'tw', 'hk'],
        'nl' => ['nl', 'be'],
        'ms' => ['my', 'sg'],
    ];

    /**
     * The valid choices in a stored language_flags value.
     *
     * @return array<string, string> language => country
     */
    public static function resolve(mixed $stored): array
    {
        $map = is_string($stored) ? json_decode($stored, true) : $stored;
        if (! is_array($map)) {
            return [];
        }

        $out = [];
        foreach ($map as $language => $country) {
            if (is_string($language) && is_string($country) && in_array($country, self::CHOICES[$language] ?? [], true)) {
                $out[$language] = $country;
            }
        }

        return $out;
    }
}
