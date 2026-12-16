<?php

namespace App\Services\Browse;

use App\Services\Relay\ImageRelay;

/**
 * A Helix-shaped stream card (StreamMapper::toCard) in the shape the browsing
 * pages render, with every image behind the relay.
 */
final class StreamCardData
{
    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public static function from(array $card): array
    {
        $images = app(ImageRelay::class);

        return [
            'id' => (string) $card['id'],
            'login' => $card['user_login'] ?? '',
            'name' => $card['user_name'] ?? '',
            'title' => $card['title'] ?? '',
            'viewers' => (int) ($card['viewer_count'] ?? 0),
            'language' => $card['language'] ?? '',
            'started_at' => $card['started_at'] ?? null,
            'tags' => array_values($card['tags'] ?? []),
            'is_mature' => (bool) ($card['is_mature'] ?? false),
            'category' => $card['game_name'] ?? null,
            'thumbnail_url' => $images->url($card['thumbnail_url'] ?? null),
            'profile_image_url' => $images->url($card['profile_image_url'] ?? null),
        ];
    }
}
