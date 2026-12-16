<?php

namespace App\Services\Twitch;

use App\Support\Twitch;

/**
 * A GraphQL stream node in the shape Helix used, so the sync keeps reading
 * the same keys.
 */
final class StreamMapper
{
    /** @return array<string, mixed> */
    public static function toHelix(array $node): array
    {
        $broadcaster = $node['broadcaster'] ?? [];
        $game = $node['game'] ?? null;

        return [
            'id' => (string) $node['id'],
            'title' => $node['title'] ?? '',
            'user_id' => (string) ($broadcaster['id'] ?? ''),
            'user_login' => $broadcaster['login'] ?? '',
            'user_name' => $broadcaster['displayName'] ?? '',
            'game_id' => isset($game['id']) ? (string) $game['id'] : null,
            'game_name' => $game['name'] ?? null,
            'viewer_count' => (int) ($node['viewersCount'] ?? 0),
            'language' => strtolower((string) ($node['language'] ?? '')),
            'thumbnail_url' => Twitch::templateFromSized($node['previewImageURL'] ?? null),
            'started_at' => $node['createdAt'] ?? null,
            'tags' => array_values(array_map(fn ($t) => (string) $t['name'], $node['freeformTags'] ?? [])),
            'is_mature' => (bool) ($broadcaster['broadcastSettings']['isMature'] ?? false),
        ];
    }

    /** @return array<string, mixed> Helix shape plus the broadcaster's avatar */
    public static function toCard(array $node): array
    {
        return self::toHelix($node) + ['profile_image_url' => $node['broadcaster']['profileImageURL'] ?? null];
    }
}
