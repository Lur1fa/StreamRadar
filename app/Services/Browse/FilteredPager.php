<?php

namespace App\Services\Browse;

use Closure;
use InvalidArgumentException;

/**
 * Fetches upstream pages until a filtered page is full, never dropping distinct items (an id seen twice is returned once).
 */
final class FilteredPager
{
    /**
     * @param  Closure(?string): array{items: list<array<string, mixed>>, cursor: ?string}  $fetch
     * @param  Closure(array<string, mixed>): bool  $keep
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    public function page(Closure $fetch, Closure $keep, ?string $cursor, int $size = 30, int $maxRequests = 5): array
    {
        if ($size < 1 || $maxRequests < 1) {
            throw new InvalidArgumentException('size and maxRequests must be at least 1.');
        }

        $items = [];
        $seen = [];
        $requests = 0;

        do {
            $result = $fetch($cursor);
            $requests++;

            foreach ($result['items'] as $item) {
                if (! $keep($item)) {
                    continue;
                }
                // Twitch pages are fetched separately, so a stream can show up on two of them.
                if (isset($item['id'])) {
                    $key = (string) $item['id'];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $items[] = $item;
            }

            $cursor = $result['cursor'] ?? null;
        } while (count($items) < $size && $cursor !== null && $requests < $maxRequests);

        return ['items' => $items, 'cursor' => $cursor];
    }
}
