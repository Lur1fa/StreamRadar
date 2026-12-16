<?php

namespace App\Services\Twitch;

use App\Support\Twitch;

class TwitchGqlService
{
    /** Logins or ids per users query. */
    private const BATCH_SIZE = 100;

    /** Results per searchFor section request (matches the limit in the query). */
    private const SEARCH_PAGE_SIZE = 20;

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
                $out[] = $this->categoryItem($edge['node']);
            }
        }

        return $out;
    }

    /** @return array{items: list<array{id: string, name: string, slug: string, viewers: int, box_art_url: ?string}>, cursor: ?string} */
    public function topCategories(?string $cursor, int $first = 30): array
    {
        $data = $this->gql->query(GqlQueries::TOP_CATEGORIES, $this->paging($first, $cursor));

        return $this->edgesPage($data['games'] ?? null, $this->browseCategory(...), 'node');
    }

    /** @return ?array{id: string, name: string, slug: string, viewers: int, followers: int, box_art_url: ?string} the category by slug, else by name */
    public function category(string $slug, ?string $name = null): ?array
    {
        $game = $this->gql->query(GqlQueries::CATEGORY_BY_SLUG, ['slug' => $slug])['game'] ?? null;
        if (empty($game) && $name !== null) {
            $game = $this->gql->query(GqlQueries::CATEGORY_BY_NAME, ['name' => $name])['game'] ?? null;
        }
        if (empty($game)) {
            return null;
        }

        return $this->browseCategory($game) + ['followers' => (int) ($game['followersCount'] ?? 0)];
    }

    /**
     * @param  list<string>  $languages  language codes, sent as Twitch's uppercase enum
     * @param  list<string>  $tags
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    public function categoryStreams(string $id, array $languages, array $tags, ?string $cursor, int $first = 30): array
    {
        $variables = ['id' => $id] + $this->paging($first, $cursor);
        if ($languages !== []) {
            $variables['languages'] = array_values(array_map('strtoupper', $languages));
        }
        if ($tags !== []) {
            $variables['tags'] = array_values($tags);
        }

        $data = $this->gql->query(GqlQueries::CATEGORY_STREAMS_FILTERED, $variables);

        return $this->edgesPage($data['game']['streams'] ?? null, StreamMapper::toCard(...), 'node');
    }

    /** @return array{items: list<array{id: string, login: string, display_name: string, profile_image_url: ?string, live: bool, viewers: ?int, category: ?string}>, cursor: ?string} */
    public function searchChannels(string $q, ?string $cursor): array
    {
        $data = $this->gql->query(GqlQueries::SEARCH_CHANNELS, $this->searchVariables($q, $cursor));

        return $this->searchPage($data['searchFor']['channels'] ?? null, fn (array $u) => [
            'id' => (string) $u['id'],
            'login' => $u['login'],
            'display_name' => $u['displayName'] ?? $u['login'],
            'profile_image_url' => $u['profileImageURL'] ?? null,
            'live' => ! empty($u['stream']),
            'viewers' => empty($u['stream']) ? null : (int) ($u['stream']['viewersCount'] ?? 0),
            'category' => $u['stream']['game']['name'] ?? null,
        ]);
    }

    /** @return array{items: list<array{id: string, name: string, slug: string, viewers: int, box_art_url: ?string}>, cursor: ?string} */
    public function searchCategoriesPage(string $q, ?string $cursor): array
    {
        $data = $this->gql->query(GqlQueries::SEARCH_GAMES, $this->searchVariables($q, $cursor));

        return $this->searchPage($data['searchFor']['games'] ?? null, $this->browseCategory(...));
    }

    /** @return array{items: list<array<string, mixed>>, cursor: ?string} */
    public function searchStreams(string $q, ?string $cursor, int $first = 30): array
    {
        $data = $this->gql->query(GqlQueries::SEARCH_STREAMS, ['q' => $q] + $this->paging($first, $cursor));

        return $this->edgesPage($data['searchStreams'] ?? null, StreamMapper::toCard(...), 'node');
    }

    /** @return array<string, mixed> */
    private function paging(int $first, ?string $cursor): array
    {
        return ['first' => $first] + ($cursor !== null ? ['after' => $cursor] : []);
    }

    /** @return array<string, mixed> */
    private function searchVariables(string $q, ?string $cursor): array
    {
        return ['q' => $q] + ($cursor !== null ? ['cursor' => $cursor] : []);
    }

    /**
     * A connection with pageInfo: the next cursor is the last edge's, and only when Twitch says there is more.
     *
     * @return array{items: list<array>, cursor: ?string}
     */
    private function edgesPage(?array $connection, callable $map, string $key): array
    {
        $edges = $connection['edges'] ?? [];
        $items = [];
        foreach ($edges as $edge) {
            if (! empty($edge[$key])) {
                $items[] = $map($edge[$key]);
            }
        }

        $last = $edges === [] ? null : (end($edges)['cursor'] ?? null);
        $more = ($connection['pageInfo']['hasNextPage'] ?? false) && $last !== null && $last !== '';

        return ['items' => $items, 'cursor' => $more ? $last : null];
    }

    /**
     * A searchFor section has a cursor but no pageInfo: there is a next page only when the
     * cursor is non-empty and a full page (SEARCH_PAGE_SIZE) came back.
     *
     * @return array{items: list<array>, cursor: ?string}
     */
    private function searchPage(?array $section, callable $map): array
    {
        $edges = $section['edges'] ?? [];
        $items = [];
        foreach ($edges as $edge) {
            if (! empty($edge['item'])) {
                $items[] = $map($edge['item']);
            }
        }

        $cursor = $section['cursor'] ?? null;
        $more = is_string($cursor) && $cursor !== '' && count($edges) >= self::SEARCH_PAGE_SIZE;

        return ['items' => $items, 'cursor' => $more ? $cursor : null];
    }

    /** @return array{id: string, name: string, slug: string, viewers: int, box_art_url: ?string} */
    private function browseCategory(array $n): array
    {
        return [
            'id' => (string) $n['id'],
            'name' => $n['name'],
            'slug' => (string) ($n['slug'] ?? ''),
            'viewers' => (int) ($n['viewersCount'] ?? 0),
            'box_art_url' => Twitch::templateFromSized($n['boxArtURL'] ?? null),
        ];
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
                    $out[] = $this->categoryItem($data["c{$i}"]);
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

    /** @return list<array<string, mixed>> cards (with the broadcaster's avatar) of the live channels */
    public function getLiveCardsByUsers(array $logins): array
    {
        $all = [];
        foreach ($this->users(GqlQueries::USERS_BY_LOGIN, 'logins', $logins) as $user) {
            if (! empty($user['stream'])) {
                $all[] = StreamMapper::toCard($user['stream']);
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

    private function categoryItem(array $n): array
    {
        return [
            'id' => (string) $n['id'],
            'name' => $n['name'],
            'box_art_url' => Twitch::templateFromSized($n['boxArtURL'] ?? null),
        ];
    }
}
