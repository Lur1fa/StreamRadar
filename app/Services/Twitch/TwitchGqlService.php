<?php

namespace App\Services\Twitch;

use App\Services\Browse\SlicedPage;
use App\Support\Twitch;
use Illuminate\Support\Facades\Cache;

class TwitchGqlService
{
    /** The most items Twitch serves on one page, and the most any list shows (it refuses cursors without its website's integrity check). */
    public const LIST_LIMIT = 100;

    /** Seconds a fetched list is reused while it is sliced. */
    private const LIST_CACHE_SECONDS = 60;

    /** Logins or ids per users query. */
    private const BATCH_SIZE = 100;

    /** Results per searchFor section request (matches the limit in the query). */
    private const SEARCH_PAGE_SIZE = 20;

    /** Category aliases per query. */
    private const CATEGORY_BATCH_SIZE = 50;

    private const VIDEO_TYPES = ['archive' => 'ARCHIVE', 'highlight' => 'HIGHLIGHT', 'upload' => 'UPLOAD'];

    private const VIDEO_SORTS = ['time' => 'TIME', 'views' => 'VIEWS'];

    private const CLIP_PERIODS = ['day' => 'LAST_DAY', 'week' => 'LAST_WEEK', 'month' => 'LAST_MONTH', 'all' => 'ALL_TIME'];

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
        return $this->listPage(GqlQueries::TOP_CATEGORIES, [], fn (array $d) => $d['games'] ?? null, $this->browseCategory(...), $cursor, $first);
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
        $variables = ['id' => $id];
        if ($languages !== []) {
            $variables['languages'] = array_values(array_map('strtoupper', $languages));
        }
        if ($tags !== []) {
            $variables['tags'] = array_values($tags);
        }

        return $this->listPage(GqlQueries::CATEGORY_STREAMS_FILTERED, $variables, fn (array $d) => $d['game']['streams'] ?? null, StreamMapper::toCard(...), $cursor, $first);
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

    /**
     * Twitch refuses cursors, so a list is fetched once as its first LIST_LIMIT items, kept for a minute and served in offset slices.
     *
     * @param  array<string, mixed>  $variables
     * @param  callable(array): ?array  $connection  picks the edges connection out of the response data
     * @return array{items: list<array>, cursor: ?string}
     */
    private function listPage(string $query, array $variables, callable $connection, callable $map, ?string $cursor, int $first): array
    {
        $variables += ['first' => self::LIST_LIMIT];

        $items = Cache::remember(
            'twitch:list:'.sha1($query.json_encode($variables)),
            self::LIST_CACHE_SECONDS,
            function () use ($query, $variables, $connection, $map) {
                $edges = $connection($this->gql->query($query, $variables))['edges'] ?? [];
                $items = [];
                foreach ($edges as $edge) {
                    if (! empty($edge['node'])) {
                        $items[] = $map($edge['node']);
                    }
                }

                return $items;
            },
        );

        return SlicedPage::slice($items, $cursor, $first);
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

    /**
     * @param  string  $type  archive|highlight|upload
     * @param  string  $sort  time|views
     * @return array{items: list<array{id: string, title: string, length_seconds: int, views: int, published_at: ?string, type: string, thumbnail_url: ?string, category: ?array{id: string, name: string}}>, cursor: ?string}
     */
    public function channelVideos(string $login, string $type, string $sort, ?string $cursor, int $first = 30): array
    {
        $variables = [
            'login' => strtolower($login),
            'type' => self::VIDEO_TYPES[$type] ?? throw new \InvalidArgumentException("Unknown video type {$type}"),
            'sort' => self::VIDEO_SORTS[$sort] ?? throw new \InvalidArgumentException("Unknown video sort {$sort}"),
        ];

        return $this->listPage(GqlQueries::CHANNEL_VIDEOS, $variables, fn (array $d) => $d['user']['videos'] ?? null, $this->videoItem(...), $cursor, $first);
    }

    /**
     * @param  string  $period  day|week|month|all
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    public function channelClips(string $login, string $period, ?string $cursor, int $first = 30): array
    {
        $variables = ['login' => strtolower($login), 'period' => $this->clipPeriod($period)];

        return $this->listPage(GqlQueries::CHANNEL_CLIPS, $variables, fn (array $d) => $d['user']['clips'] ?? null, $this->clipItem(...), $cursor, $first);
    }

    /**
     * @param  string  $period  day|week|month|all
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    public function categoryClips(string $categoryId, string $period, ?string $cursor, int $first = 30): array
    {
        $variables = ['id' => $categoryId, 'period' => $this->clipPeriod($period)];

        return $this->listPage(GqlQueries::CATEGORY_CLIPS, $variables, fn (array $d) => $d['game']['clips'] ?? null, $this->clipItem(...), $cursor, $first);
    }

    /** @return ?array{id: string, title: string, length_seconds: int, views: int, published_at: ?string, type: string, thumbnail_url: ?string, category: ?array{id: string, name: string}, owner: array{id: string, login: string, display_name: string, profile_image_url: ?string}} */
    public function video(string $id): ?array
    {
        $v = $this->gql->query(GqlQueries::VIDEO, ['id' => $id])['video'] ?? null;
        if (empty($v) || empty($v['owner'])) {
            return null;
        }

        return $this->videoItem($v) + ['owner' => $this->user($v['owner'])];
    }

    /**
     * @return ?array{value: string, signature: string} null when the video does not exist
     *                                                  (Twitch answers a null token without errors)
     */
    public function videoPlaybackToken(string $id): ?array
    {
        // No X-Device-Id on purpose: Twitch buckets device ids into a new windowed
        // VOD format (IVS) that plays only ~30 s. Requests without one get the classic playlists.
        $data = $this->gql->query(GqlQueries::VIDEO_TOKEN, ['id' => $id]);

        $token = $data['videoPlaybackAccessToken'] ?? null;
        if ($token === null) {
            return null;
        }
        if (! is_array($token) || empty($token['value']) || empty($token['signature'])) {
            throw new TwitchUnavailable('Twitch returned no video playback token');
        }

        return ['value' => $token['value'], 'signature' => $token['signature']];
    }

    /** @return ?array<string, mixed> the clip with its playback token and MP4 qualities */
    public function clip(string $slug): ?array
    {
        $c = $this->gql->query(GqlQueries::CLIP, ['slug' => $slug])['clip'] ?? null;
        if (empty($c)) {
            return null;
        }

        $token = $c['playbackAccessToken'] ?? null;
        $qualities = [];
        foreach ($c['videoQualities'] ?? [] as $q) {
            if (! empty($q['sourceURL'])) {
                $qualities[] = [
                    'quality' => (string) ($q['quality'] ?? ''),
                    'frame_rate' => (float) ($q['frameRate'] ?? 0),
                    'source_url' => $q['sourceURL'],
                ];
            }
        }

        return $this->clipItem($c) + [
            'token' => ['value' => (string) ($token['value'] ?? ''), 'signature' => (string) ($token['signature'] ?? '')],
            'qualities' => $qualities,
        ];
    }

    /**
     * About 60 chat messages around an offset. Cursor paging needs an integrity token, so replay moves by offset.
     *
     * @return list<array{id: string, offset: int, login: string, name: string, color: ?string, badges: list<array{set: string, version: string}>, fragments: list<array{text: string, emote_id: ?string}>}>
     */
    public function videoComments(string $id, int $offsetSeconds): array
    {
        $data = $this->gql->query(GqlQueries::VIDEO_COMMENTS, ['id' => $id, 'offset' => $offsetSeconds]);

        $out = [];
        foreach ($data['video']['comments']['edges'] ?? [] as $edge) {
            $n = $edge['node'] ?? null;
            if (empty($n)) {
                continue;
            }
            $message = $n['message'] ?? [];
            $out[] = [
                'id' => (string) $n['id'],
                'offset' => (int) ($n['contentOffsetSeconds'] ?? 0),
                'login' => (string) ($n['commenter']['login'] ?? ''),
                'name' => (string) ($n['commenter']['displayName'] ?? $n['commenter']['login'] ?? ''),
                'color' => $message['userColor'] ?? null,
                'badges' => array_map(
                    fn ($b) => ['set' => (string) $b['setID'], 'version' => (string) $b['version']],
                    array_values(array_filter($message['userBadges'] ?? [], fn ($b) => isset($b['setID'], $b['version']))),
                ),
                'fragments' => array_map(
                    fn ($f) => ['text' => (string) ($f['text'] ?? ''), 'emote_id' => isset($f['emote']['emoteID']) ? (string) $f['emote']['emoteID'] : null],
                    array_values($message['fragments'] ?? []),
                ),
            ];
        }

        return $out;
    }

    private function clipPeriod(string $period): string
    {
        return self::CLIP_PERIODS[$period] ?? throw new \InvalidArgumentException("Unknown clip period {$period}");
    }

    /** @return array{id: string, name: string}|null */
    private function gameRef(mixed $game): ?array
    {
        return empty($game['id']) ? null : ['id' => (string) $game['id'], 'name' => (string) ($game['name'] ?? '')];
    }

    private function videoItem(array $v): array
    {
        return [
            'id' => (string) $v['id'],
            'title' => (string) ($v['title'] ?? ''),
            'length_seconds' => (int) ($v['lengthSeconds'] ?? 0),
            'views' => (int) ($v['viewCount'] ?? 0),
            'published_at' => $v['publishedAt'] ?? null,
            'type' => (string) ($v['broadcastType'] ?? ''),
            'thumbnail_url' => Twitch::templateFromSized($v['previewThumbnailURL'] ?? null),
            'category' => $this->gameRef($v['game'] ?? null),
        ];
    }

    private function clipItem(array $c): array
    {
        $person = fn (mixed $u) => empty($u['login']) ? null : ['login' => $u['login'], 'display_name' => $u['displayName'] ?? $u['login']];

        return [
            'id' => (string) $c['id'],
            'slug' => (string) ($c['slug'] ?? ''),
            'title' => (string) ($c['title'] ?? ''),
            'views' => (int) ($c['viewCount'] ?? 0),
            'duration_seconds' => (int) round((float) ($c['durationSeconds'] ?? 0)),
            'created_at' => $c['createdAt'] ?? null,
            'thumbnail_url' => Twitch::templateFromSized($c['thumbnailURL'] ?? null),
            'broadcaster' => $person($c['broadcaster'] ?? null) ?? ['login' => '', 'display_name' => ''],
            'curator' => $person($c['curator'] ?? null),
            'category' => $c['game']['name'] ?? null,
        ];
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
