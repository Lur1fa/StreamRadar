<?php

namespace App\Services\Radar;

use App\Support\TitleWords;

/** Whether a stream passes a category's effective filters (Category::effectiveFilters()). */
final class StreamFilters
{
    /**
     * @param  array<string, mixed>  $stream  Helix-shaped: viewer_count, user_login, language, title
     * @param  array<string, mixed>  $filters  min_viewers, min_avg_viewers, languages, keywords
     * @param  array<string, int|null>  $avgViewersMap  average viewers by lower-case login
     */
    public static function passes(array $stream, array $filters, array $avgViewersMap = []): bool
    {
        if (! empty($filters['min_viewers']) && ($stream['viewer_count'] ?? 0) < $filters['min_viewers']) {
            return false;
        }

        if (! empty($filters['min_avg_viewers'])) {
            $login = strtolower($stream['user_login'] ?? '');
            $avg = $avgViewersMap[$login] ?? ($stream['viewer_count'] ?? 0);
            if ($avg < $filters['min_avg_viewers']) {
                return false;
            }
        }

        if (! empty($filters['languages'])
            && ! in_array(strtolower($stream['language'] ?? ''), array_map('strtolower', $filters['languages']), true)) {
            return false;
        }

        if (! empty($filters['keywords']) && ! TitleWords::inTitle($stream['title'] ?? '', $filters['keywords'])) {
            return false;
        }

        return true;
    }
}
