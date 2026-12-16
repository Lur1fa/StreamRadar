<?php

namespace App\Services\Twitch;

use App\Support\Twitch;

class TwitchGqlService
{
    /** Logins or ids per users query. */
    private const BATCH_SIZE = 100;

    /** Category aliases per query. */
    private const CATEGORY_BATCH_SIZE = 50;

    public function __construct(private GqlClient $gql) {}

    /** @return array<int, array{id: string, name: string, box_art_url: ?string}> */
    public function searchCategories(string $query, int $limit = 20): array
    {
        $data = $this->gql->query(GqlQueries::SEARCH_CATEGORIES, ['query' => $query, 'first' => $limit]);

        $out = [];
        foreach ($data['searchCategories']['edges'] ?? [] as $edge) {
            if (! empty($edge['node'])) {
                $out[] = $this->category($edge['node']);
            }
        }

        return $out;
    }

    /** @return array<int, array{id: string, name: string, box_art_url: ?string}> in input order */
    public function getCategories(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values($ids), self::CATEGORY_BATCH_SIZE) as $chunk) {
            $variables = [];
            foreach ($chunk as $i => $id) {
                $variables["id{$i}"] = (string) $id;
            }
            $data = $this->gql->query(GqlQueries::categoriesById(count($chunk)), $variables);
            foreach (array_keys($chunk) as $i) {
                if (! empty($data["c{$i}"])) {
                    $out[] = $this->category($data["c{$i}"]);
                }
            }
        }

        return $out;
    }

    /** @return list<array{setID: string, version: string, imageURL: ?string}> */
    private function badgeList(mixed $list): array
    {
        if (! is_array($list)) {
            return [];
        }

        return array_values(array_filter($list, fn ($b) => is_array($b) && isset($b['setID'], $b['version'])));
    }

    /** @return array{global: list<array{setID: string, version: string, imageURL: ?string}>, channel: list<array{setID: string, version: string, imageURL: ?string}>} */
    public function getBadges(string $channelId): array
    {
        $data = $this->gql->query(GqlQueries::BADGES, ['id' => $channelId]);

        return [
            'global' => $this->badgeList($data['badges'] ?? null),
            'channel' => $this->badgeList($data['user']['broadcastBadges'] ?? null),
        ];
    }

    /**
     * Streams of a category, most viewed first, following cursors.
     *
     * @return array<int, array<string, mixed>> Helix-shaped streams
     */
    public function getAllStreamsForCategory(string $gameId, int $maxPages = 5): array
    {
        $all = [];
        $after = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $variables = ['id' => $gameId, 'first' => 100];
            if ($after !== null) {
                $variables['after'] = $after;
            }
            $streams = $this->gql->query(GqlQueries::CATEGORY_STREAMS, $variables)['game']['streams'] ?? null;
            $edges = $streams['edges'] ?? [];

            if (empty($edges)) {
                break;
            }

            foreach ($edges as $edge) {
                $all[] = StreamMapper::toHelix($edge['node']);
            }

            $after = end($edges)['cursor'] ?? null;
            if (! ($streams['pageInfo']['hasNextPage'] ?? false) || $after === null) {
                break;
            }
        }

        return $all;
    }

    /** @return array<int, array<string, mixed>> Helix-shaped streams of the live channels */
    public function getStreamsByUsers(array $logins): array
    {
        $all = [];
        foreach ($this->users(GqlQueries::USERS_BY_LOGIN, 'logins', $logins) as $user) {
            if (! empty($user['stream'])) {
                $all[] = StreamMapper::toHelix($user['stream']);
            }
        }

        return $all;
    }

    /**
     * One channel with its live stream and last broadcast. Null when the user does not exist.
     *
     * @return ?array{id: string, login: string, display_name: string, description: string, profile_image_url: ?string, followers: int, stream: ?array{title: string, category: ?array{id: string, name: string}, viewers: int, started_at: ?string, tags: array<int, string>, is_mature: bool}, last_broadcast: ?array{started_at: ?string, title: string, category: ?string}}
     */
    public function getChannel(string $login): ?array
    {
        $u = $this->gql->query(GqlQueries::CHANNEL, ['login' => strtolower($login)])['user'] ?? null;
        if (empty($u)) {
            return null;
        }

        $stream = null;
        if (! empty($u['stream'])) {
            $s = StreamMapper::toHelix($u['stream']);
            $stream = [
                'title' => $s['title'],
                'category' => $s['game_id'] !== null ? ['id' => $s['game_id'], 'name' => (string) $s['game_name']] : null,
                'viewers' => $s['viewer_count'],
                'started_at' => $s['started_at'],
                'tags' => $s['tags'],
                'is_mature' => $s['is_mature'],
            ];
        }

        $last = $u['lastBroadcast'] ?? null;

        return [
            'id' => (string) $u['id'],
            'login' => $u['login'],
            'display_name' => $u['displayName'] ?? $u['login'],
            'description' => (string) ($u['description'] ?? ''),
            'profile_image_url' => $u['profileImageURL'] ?? null,
            'followers' => (int) ($u['followers']['totalCount'] ?? 0),
            'stream' => $stream,
            'last_broadcast' => empty($last) ? null : [
                'started_at' => $last['startedAt'] ?? null,
                'title' => (string) ($last['title'] ?? ''),
                'category' => $last['game']['name'] ?? null,
            ],
        ];
    }

    /** @return array<int, array{id: string, login: string, display_name: string, profile_image_url: ?string}> */
    public function getUsers(array $logins): array
    {
        return array_map($this->user(...), $this->users(GqlQueries::USERS_BY_LOGIN, 'logins', $logins));
    }

    /** @return array<int, array{id: string, login: string, display_name: string, profile_image_url: ?string}> */
    public function getUsersByIds(array $ids): array
    {
        return array_map($this->user(...), $this->users(GqlQueries::USERS_BY_ID, 'ids', $ids));
    }

    /** @return array{value: string, signature: string} */
    public function streamPlaybackToken(string $login, string $deviceId): array
    {
        $data = $this->gql->persisted(
            'PlaybackAccessToken',
            $this->gql->playbackHash(),
            ['isLive' => true, 'login' => $login, 'isVod' => false, 'vodID' => '', 'playerType' => 'site', 'platform' => 'web'],
            GqlQueries::PLAYBACK_TOKEN,
            ['X-Device-Id' => $deviceId],
        );

        $token = $data['streamPlaybackAccessToken'] ?? null;
        if (! is_array($token) || empty($token['value']) || empty($token['signature'])) {
            throw new TwitchUnavailable('Twitch returned no playback token');
        }

        return ['value' => $token['value'], 'signature' => $token['signature']];
    }

    /** @return array<int, array<string, mixed>> raw user nodes, BATCH_SIZE per request */
    private function users(string $query, string $variable, array $values): array
    {
        $all = [];
        foreach (array_chunk(array_values($values), self::BATCH_SIZE) as $chunk) {
            foreach ($this->gql->query($query, [$variable => $chunk])['users'] ?? [] as $user) {
                if (! empty($user)) {
                    $all[] = $user;
                }
            }
        }

        return $all;
    }

    private function user(array $u): array
    {
        return [
            'id' => (string) $u['id'],
            'login' => $u['login'],
            'display_name' => $u['displayName'] ?? $u['login'],
            'profile_image_url' => $u['profileImageURL'] ?? null,
        ];
    }

    private function category(array $n): array
    {
        return [
            'id' => (string) $n['id'],
            'name' => $n['name'],
            'box_art_url' => Twitch::templateFromSized($n['boxArtURL'] ?? null),
        ];
    }
}
