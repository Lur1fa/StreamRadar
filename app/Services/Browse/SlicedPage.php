<?php

namespace App\Services\Browse;

/**
 * Serves a list that was fetched once as numeric-offset slices. Twitch refuses its own cursors,
 * so the cursor here is just the offset of the next slice.
 */
final class SlicedPage
{
    /** A first page (null) or an offset this class handed out. Anything else is not worth fetching a list for. */
    public static function isValid(?string $cursor): bool
    {
        return $cursor === null || preg_match('/^(0|[1-9][0-9]{0,2})\z/', $cursor) === 1;
    }

    /**
     * @param  list<array>  $all
     * @return array{items: list<array>, cursor: ?string}
     */
    public static function slice(array $all, ?string $cursor, int $size = 30): array
    {
        if (! self::isValid($cursor)) {
            return ['items' => [], 'cursor' => null];
        }
        $offset = $cursor === null ? 0 : (int) $cursor;

        $all = array_values($all);
        if ($offset >= count($all) && $offset > 0) {
            return ['items' => [], 'cursor' => null];
        }

        $next = $offset + $size;

        return [
            'items' => array_slice($all, $offset, $size),
            'cursor' => $next < count($all) ? (string) $next : null,
        ];
    }
}
