<?php

namespace App\Services\Twitch;

use App\Services\Browse\SlicedPage;
use App\Support\Twitch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TwitchGqlService
{
    /** The most items Twitch serves on one page, and the most any list shows (it refuses cursors without its website's integrity check). */
    public const LIST_LIMIT = 100;

    /** Twitch's cap on the top-level streams list. */
    public const TOP_STREAMS_LIMIT = 30;

    /** The most languages a sync scans for one category, one request each. */
    public const MAX_SCAN_LANGUAGES = 10;

    /** Seconds a fetched list is reused while it is sliced. */
    private const LIST_CACHE_SECONDS = 60;

    /** How long the list behind "Load more" is kept; the first page refreshes after LIST_CACHE_SECONDS. */
    private const PAGING_CACHE_SECONDS = 600;

    /** How long a channel's About and schedule data is reused. */
    private const ABOUT_CACHE_SECONDS = 600;

    /** A planned stream without an end counts as running for this long. */
    private const OPEN_END_HOURS = 3;

    /** How far ahead the schedule of several channels looks, and how many planned streams it keeps: about 7 days of 140 channels that stream daily. */
    private const SCHEDULE_DAYS = 7;

    private const FOLLOWED_SCHEDULE_LIMIT = 1000;

    /** Logins or ids per users query. */
    private const BATCH_SIZE = 100;

    /** Videos and clips of followed channels: how many each channel adds, how many the merged list keeps, and how long it is reused. */
    private const VIDEOS_PER_CHANNEL = 20;

    private const CLIPS_PER_CHANNEL = 10;

    private const FOLLOWED_LIST_LIMIT = 300;

    private const FOLLOWED_LIST_CACHE_SECONDS = 300;

    /** What a users query is made for. An empty answer with an error for one of these doesn't mean that there is none. */
    private const USER_PARTS = ['stream', 'clips', 'channel', 'channel.schedule', 'channel.schedule.segmentList'];

    /** Category aliases per query. */
    private const CATEGORY_BATCH_SIZE = 50;

    /** What a page may ask for => what Twitch calls it. */
    public const VIDEO_TYPES = ['archive' => 'ARCHIVE', 'highlight' => 'HIGHLIGHT', 'upload' => 'UPLOAD'];

    public const VIDEO_SORTS = ['time' => 'TIME', 'views' => 'VIEWS'];

    public const CLIP_PERIODS = ['day' => 'LAST_DAY', 'week' => 'LAST_WEEK', 'month' => 'LAST_MONTH', 'all' => 'ALL_TIME'];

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
        return $this->listPage(GqlQueries::CATEGORY_STREAMS_FILTERED, $this->categoryStreamVariables($id, $languages, $tags), fn (array $d) => $d['game']['streams'] ?? null, StreamMapper::toCard(...), $cursor, $first);
    }

    /**
     * How many of a category's streams pass $keep, from the list categoryStreams() keeps. `more` is true when Twitch
     * has streams beyond that list, so the count is only the least there are.
     *
     * @param  list<string>  $languages
     * @param  list<string>  $tags
     * @param  \Closure(array<string, mixed>): bool  $keep
     * @return array{count: int, more: bool}
     */
    public function categoryStreamCount(string $id, array $languages, array $tags, \Closure $keep): array
    {
        $streams = $this->categoryStreams($id, $languages, $tags, null, self::LIST_LIMIT)['items'];
        $variables = $this->categoryStreamVariables($id, $languages, $tags) + ['first' => self::LIST_LIMIT];

        return [
            'count' => collect($streams)->filter($keep)->unique('id')->count(),
            'more' => Cache::get($this->listKey(GqlQueries::CATEGORY_STREAMS_FILTERED, $variables).':more', true),
        ];
    }

    /**
     * @param  list<string>  $languages
     * @param  list<string>  $tags
     * @return array<string, mixed>
     */
    private function categoryStreamVariables(string $id, array $languages, array $tags): array
    {
        $variables = ['id' => $id] + $this->languageVariables($languages);
        if ($tags !== []) {
            $variables['tags'] = array_values($tags);
        }

        return $variables;
    }

    /** @return array{items: list<array{id: string, login: string, display_name: string, profile_image_url: ?string, live: bool, viewers: ?int, category: ?string}>, cursor: ?string} */
    public function searchChannels(string $q, ?string $cursor): array
    {
        return $this->listPage(GqlQueries::SEARCH_USERS, ['q' => $q], fn (array $d) => $d['searchUsers'] ?? null, fn (array $u) => [
            'id' => (string) $u['id'],
            'login' => $u['login'],
            'display_name' => $u['displayName'] ?? $u['login'],
            'profile_image_url' => $u['profileImageURL'] ?? null,
            'live' => ! empty($u['stream']),
            'viewers' => empty($u['stream']) ? null : (int) ($u['stream']['viewersCount'] ?? 0),
            'category' => $u['stream']['game']['name'] ?? null,
        ], $cursor, 30);
    }

    /** @return array{items: list<array{id: string, name: string, slug: string, viewers: int, box_art_url: ?string}>, cursor: ?string} */
    public function searchCategoriesPage(string $q, ?string $cursor): array
    {
        return $this->listPage(GqlQueries::SEARCH_GAMES, ['q' => $q], fn (array $d) => $d['searchCategories'] ?? null, $this->browseCategory(...), $cursor, 30);
    }

    /** @return array{items: list<array<string, mixed>>, cursor: ?string} */
    public function searchStreams(string $q, ?string $cursor, int $first = 30): array
    {
        return $this->listPage(GqlQueries::SEARCH_STREAMS, ['q' => $q], fn (array $d) => $d['searchStreams'] ?? null, StreamMapper::toCard(...), $cursor, $first);
    }

    /**
     * Twitch's top live channels: one request for its 30-stream cap, never a cursor, kept for a minute. Languages and a
     * tag narrow the list on Twitch's side; each combination is cached on its own.
     *
     * @param  list<string>  $languages
     * @param  list<string>  $tags
     * @return list<array<string, mixed>> Helix-shaped stream cards
     */
    public function topStreams(array $languages = [], array $tags = []): array
    {
        $languages = self::scanLanguages($languages);
        $filtered = $languages !== [] || $tags !== [];
        $key = 'twitch:top-streams'.($filtered ? ':'.sha1(implode(',', $languages).'|'.implode(',', $tags)) : '');

        return Cache::remember($key, self::LIST_CACHE_SECONDS, function () use ($languages, $tags, $filtered) {
            $variables = ['first' => self::TOP_STREAMS_LIMIT];
            if ($filtered) {
                $variables += $this->languageVariables($languages);
                if ($tags !== []) {
                    $variables['tags'] = array_values($tags);
                }
            }
            $data = $this->gql->query($filtered ? GqlQueries::TOP_STREAMS_FILTERED : GqlQueries::TOP_STREAMS, $variables);
            if (! isset($data['streams'])) {
                throw new TwitchUnavailable('Twitch returned no top streams');
            }
            $edges = $data['streams']['edges'] ?? [];

            return array_values(array_map(
                fn (array $edge) => StreamMapper::toCard($edge['node']),
                array_filter($edges, fn ($edge) => ! empty($edge['node'])),
            ));
        });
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
        if (! SlicedPage::isValid($cursor)) {
            return ['items' => [], 'cursor' => null];
        }

        $variables += ['first' => self::LIST_LIMIT];

        return $this->cachedPage($query, $variables, self::LIST_CACHE_SECONDS, fn () => $this->fetchList($query, $variables, $connection, $map), $cursor, $first);
    }

    /**
     * One slice of a list that $fetch loads whole; $query and $variables name it in the cache.
     *
     * @param  array<string, mixed>  $variables
     * @param  \Closure(): list<array>  $fetch
     * @return array{items: list<array>, cursor: ?string}
     */
    private function cachedPage(string $query, array $variables, int $seconds, \Closure $fetch, ?string $cursor, int $first): array
    {
        $key = $this->listKey($query, $variables);
        $load = function () use ($key, $fetch) {
            $items = $fetch();
            Cache::put($key.':paging', $items, self::PAGING_CACHE_SECONDS);

            return $items;
        };

        // Later slices read the copy kept for PAGING_CACHE_SECONDS, so a list that re-sorts when
        // the first page refreshes cannot shift the offsets under a viewer who is paging through it.
        $items = $cursor !== null ? Cache::get($key.':paging') : null;
        $items ??= $cursor !== null ? $load() : Cache::remember($key, $seconds, $load);

        return SlicedPage::slice($items, $cursor, $first);
    }

    /** @param  array<string, mixed>  $variables */
    private function listKey(string $query, array $variables): string
    {
        return 'twitch:list:'.sha1($query.json_encode($variables));
    }

    /** @return list<array> */
    private function fetchList(string $query, array $variables, callable $connection, callable $map): array
    {
        $page = $connection($this->gql->query($query, $variables));
        // Twitch can stop short of LIST_LIMIT and still have more, so the number of items doesn't tell.
        Cache::put($this->listKey($query, $variables).':more', (bool) ($page['pageInfo']['hasNextPage'] ?? false), self::PAGING_CACHE_SECONDS);
        $edges = $page['edges'] ?? [];
        $items = [];
        foreach ($edges as $edge) {
            if (! empty($edge['node'])) {
                $items[] = $map($edge['node']);
            }
        }

        return $items;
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
     * Streams of a category, most viewed first. Twitch refuses cursors, so this is one request of $first streams, or one per language when
     * given, merged by stream id.
     *
     * @param  list<string>  $languages  language codes; codes Twitch does not know are ignored, and at most MAX_SCAN_LANGUAGES are scanned
     * @return array<int, array<string, mixed>> Helix-shaped streams
     */
    public function getAllStreamsForCategory(string $gameId, array $languages = [], int $first = 100): array
    {
        $requested = $languages;
        $languages = self::scanLanguages($languages);
        if ($requested !== [] && $languages === []) {
            return [];
        }
        $scans = $languages === [] ? [[]] : array_map(fn (string $l) => [$l], $languages);

        $all = [];
        foreach ($scans as $scan) {
            $variables = ['id' => $gameId, 'first' => $first] + $this->languageVariables($scan);
            $game = $this->gql->query(GqlQueries::CATEGORY_STREAMS_FILTERED, $variables)['game'] ?? null;
            if ($game !== null && ! isset($game['streams'])) {
                // An empty list would make the sync remove every stream it has stored.
                throw new TwitchUnavailable('Twitch returned no stream list for the category');
            }
            foreach ($game['streams']['edges'] ?? [] as $edge) {
                if (! empty($edge['node'])) {
                    $stream = StreamMapper::toHelix($edge['node']);
                    $all[$stream['id']] ??= $stream;
                }
            }
        }

        return array_values($all);
    }

    /**
     * The languages a scan really queries: lowercase, unique, known to Twitch, in the given order, capped.
     *
     * @param  list<string>  $languages
     * @return list<string>
     */
    public static function scanLanguages(array $languages): array
    {
        $known = array_values(array_unique(array_filter(
            array_map(fn ($l) => strtolower(trim((string) $l)), $languages),
            fn (string $l) => in_array($l, Twitch::LANGUAGES, true),
        )));

        if (count($known) > self::MAX_SCAN_LANGUAGES) {
            Log::debug('Category scan limited to '.self::MAX_SCAN_LANGUAGES.' languages', ['ignored' => array_slice($known, self::MAX_SCAN_LANGUAGES)]);
        }

        return array_slice($known, 0, self::MAX_SCAN_LANGUAGES);
    }

    /**
     * @param  list<string>  $languages  language codes, sent as Twitch's uppercase enum
     * @return array{languages?: list<string>}
     */
    private function languageVariables(array $languages): array
    {
        return $languages === [] ? [] : ['languages' => array_values(array_map('strtoupper', $languages))];
    }

    /**
     * @param  list<string>  $failed  set to the logins Twitch could not look up, which may be live or not
     * @return array<int, array<string, mixed>> Helix-shaped streams of the live channels
     */
    public function getStreamsByUsers(array $logins, array &$failed = []): array
    {
        $all = [];
        foreach ($this->users(GqlQueries::USERS_BY_LOGIN, 'logins', $logins, failed: $failed) as $user) {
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

    /**
     * What several channels have planned for the next days in one list, next one first.
     *
     * @param  array<string>  $logins
     * @return list<array{start_at: string, end_at: ?string, title: ?string, category: ?string, owner: array{id: string, login: string, display_name: string, profile_image_url: ?string}}>
     */
    public function scheduleByUsers(array $logins): array
    {
        $logins = $this->loginSet($logins);
        if ($logins === []) {
            return [];
        }

        $within = fn (array $items, Carbon $end) => $this->upcoming(array_filter($items, fn (array $s) => Carbon::parse($s['start_at'])->lessThan($end)));

        $items = Cache::remember($this->listKey(GqlQueries::USERS_SCHEDULE, ['logins' => $logins]), self::FOLLOWED_LIST_CACHE_SECONDS, function () use ($logins, $within) {
            $items = $failed = [];
            foreach ($this->users(GqlQueries::USERS_SCHEDULE, 'logins', $logins, failed: $failed) as $user) {
                foreach ($this->scheduleItems($user['channel']['schedule'] ?? null) as $item) {
                    $items[] = $item + ['owner' => $this->user($user)];
                }
            }

            if ($items === [] && $failed !== []) {
                throw new TwitchUnavailable('Twitch could not look up the schedules');
            }

            // Up to the last moment at which the cached list is read.
            $end = now()->addDays(self::SCHEDULE_DAYS)->addSeconds(self::FOLLOWED_LIST_CACHE_SECONDS);

            return array_slice($within($items, $end), 0, self::FOLLOWED_SCHEDULE_LIMIT);
        });

        return $within($items, now()->addDays(self::SCHEDULE_DAYS));
    }

    /**
     * A channel's description, panels, social links and upcoming schedule, in one request cached per login. Null when the user does not exist.
     * Extension panels and panels with no title, text or image are skipped; links that are not https become null (socials are dropped).
     * Social names are lowercased (Twitch mixes cases); upcoming segments are sorted by start.
     *
     * @return ?array{description: ?string, panels: list<array{title: ?string, description: ?string, image_url: ?string, link_url: ?string}>, socials: list<array{name: string, title: ?string, url: string}>, schedule: list<array{start_at: string, end_at: ?string, title: ?string, category: ?string}>}
     */
    public function channelAbout(string $login): ?array
    {
        $login = strtolower($login);
        $about = Cache::remember("twitch:channel-about:{$login}", self::ABOUT_CACHE_SECONDS, function () use ($login) {
            $u = $this->gql->query(GqlQueries::CHANNEL_ABOUT, ['login' => $login])['user'] ?? null;

            // An unknown user is cached as false: null would read as a miss.
            return empty($u) ? false : $this->aboutItem($u);
        });

        if ($about === false) {
            return null;
        }

        // Filtered on every read, so a cached list never shows a segment that has ended since.
        $about['schedule'] = $this->upcoming($about['schedule']);

        return $about;
    }

    private function aboutItem(array $u): array
    {
        $panels = [];
        foreach ($u['panels'] ?? [] as $p) {
            if (($p['__typename'] ?? null) !== 'DefaultPanel') {
                continue;
            }
            $panel = [
                'title' => $this->text($p['title'] ?? null),
                'description' => $this->text($p['description'] ?? null),
                'image_url' => $this->text($p['imageURL'] ?? null),
                'link_url' => $this->httpsUrl($p['linkURL'] ?? null),
            ];
            if ($panel['title'] !== null || $panel['description'] !== null || $panel['image_url'] !== null) {
                $panels[] = $panel;
            }
        }

        $socials = [];
        foreach ($u['channel']['socialMedias'] ?? [] as $social) {
            $name = $this->text($social['name'] ?? null);
            $url = $this->httpsUrl($social['url'] ?? null);
            if ($name !== null && $url !== null) {
                $socials[] = ['name' => strtolower($name), 'title' => $this->text($social['title'] ?? null), 'url' => $url];
            }
        }

        return [
            'description' => $this->text($u['description'] ?? null),
            'panels' => $panels,
            'socials' => $socials,
            'schedule' => $this->scheduleItems($u['channel']['schedule'] ?? null),
        ];
    }

    /**
     * The planned streams of a channel. Cancelled ones are left out, and so are those that start during a break the channel has announced.
     *
     * @return list<array{start_at: string, end_at: ?string, title: ?string, category: ?string}>
     */
    private function scheduleItems(?array $schedule): array
    {
        $breakStart = $this->time($schedule['interruption']['startAt'] ?? null);
        $breakEnd = $this->time($schedule['interruption']['endAt'] ?? null);
        $inBreak = fn (string $start) => $breakStart !== null && $breakEnd !== null
            && strtotime($start) >= strtotime($breakStart) && strtotime($start) < strtotime($breakEnd);

        $items = [];
        foreach ($schedule['segmentList']['edges'] ?? [] as $edge) {
            $segment = $edge['node'] ?? [];
            $start = $this->time($segment['startAt'] ?? null);
            if ($start === null || ! empty($segment['isCancelled']) || $inBreak($start)) {
                continue;
            }
            $items[] = [
                'start_at' => $start,
                'end_at' => $this->time($segment['endAt'] ?? null),
                'title' => $this->text($segment['title'] ?? null),
                'category' => $this->text($segment['categories'][0]['name'] ?? null),
            ];
        }

        return $items;
    }

    /** The planned streams that aren't over, next one first. */
    private function upcoming(array $items): array
    {
        $now = now();
        $upcoming = array_filter($items, fn (array $s) => ($s['end_at'] !== null ? Carbon::parse($s['end_at']) : Carbon::parse($s['start_at'])->addHours(self::OPEN_END_HOURS))->greaterThan($now));
        usort($upcoming, fn (array $a, array $b) => strtotime($a['start_at']) <=> strtotime($b['start_at']));

        return $upcoming;
    }

    /** Trimmed text, or null when empty. */
    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    /** An https URL with a host and no userinfo (as ImageRelay requires), else null. */
    private function httpsUrl(mixed $url): ?string
    {
        $url = $this->text($url);
        $parts = $url === null ? false : parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }

    /** A timestamp as Twitch sent it, or null when it is missing or unreadable. */
    private function time(mixed $value): ?string
    {
        $value = $this->text($value);

        return $value !== null && strtotime($value) !== false ? $value : null;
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

    /** @return array{id: string, login: string, display_name: string, profile_image_url: ?string, created_at: ?string}|null */
    public function userCard(string $login): ?array
    {
        $u = $this->gql->query(GqlQueries::USER_CARD, ['login' => strtolower($login)])['user'] ?? null;

        return empty($u) ? null : [...$this->user($u), 'created_at' => $u['createdAt'] ?? null];
    }

    /**
     * A live playback token, asked for as the given Twitch player type and
     * platform (e.g. `popout`/`web`); see PlayerTypes.
     *
     * @return array{value: string, signature: string}
     */
    public function streamPlaybackToken(string $login, string $deviceId, string $playerType = 'site', string $platform = 'web'): array
    {
        $data = $this->gql->persisted(
            'PlaybackAccessToken',
            $this->gql->playbackHash(),
            ['isLive' => true, 'login' => $login, 'isVod' => false, 'vodID' => '', 'playerType' => $playerType, 'platform' => $platform],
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
     * The newest videos of several channels as one list, newest first. A recording that is still running is left out:
     * it has no thumbnail yet, and its channel is live.
     *
     * @param  list<string>  $logins
     * @param  ?string  $type  archive|highlight|upload, null for all
     * @return array{items: list<array<string, mixed>>, cursor: ?string} items as from channelVideos(), each with its `owner`
     */
    public function videosByUsers(array $logins, ?string $type, ?string $cursor, int $first = 30): array
    {
        $twitchType = $type === null ? null : (self::VIDEO_TYPES[$type] ?? throw new \InvalidArgumentException("Unknown video type {$type}"));
        $logins = $this->loginSet($logins);
        if ($logins === [] || ! SlicedPage::isValid($cursor)) {
            return ['items' => [], 'cursor' => null];
        }

        $variables = ['first' => self::VIDEOS_PER_CHANNEL, 'type' => $twitchType];
        $fetch = function () use ($logins, $variables) {
            $items = [];
            foreach ($this->users(GqlQueries::USERS_VIDEOS, 'logins', $logins, $variables) as $user) {
                foreach ($user['videos']['edges'] ?? [] as $edge) {
                    if (! empty($edge['node']) && ($edge['node']['status'] ?? null) !== 'RECORDING') {
                        $items[] = $this->videoItem($edge['node']) + ['owner' => $this->user($user)];
                    }
                }
            }
            usort($items, fn (array $a, array $b) => strtotime((string) $b['published_at']) <=> strtotime((string) $a['published_at']));

            return array_slice($items, 0, self::FOLLOWED_LIST_LIMIT);
        };

        return $this->cachedPage(GqlQueries::USERS_VIDEOS, ['logins' => $logins] + $variables, self::FOLLOWED_LIST_CACHE_SECONDS, $fetch, $cursor, $first);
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
     * The most viewed clips of several channels in one list, most viewed first.
     *
     * @param  array<string>  $logins
     * @param  string  $period  day|week|month|all
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    public function clipsByUsers(array $logins, string $period, ?string $cursor, int $first = 30): array
    {
        $variables = ['first' => self::CLIPS_PER_CHANNEL, 'period' => $this->clipPeriod($period)];
        $logins = $this->loginSet($logins);
        if ($logins === [] || ! SlicedPage::isValid($cursor)) {
            return ['items' => [], 'cursor' => null];
        }

        $fetch = function () use ($logins, $variables) {
            $items = $failed = [];
            foreach ($this->users(GqlQueries::USERS_CLIPS, 'logins', $logins, $variables, $failed) as $user) {
                foreach ($user['clips']['edges'] ?? [] as $edge) {
                    if (! empty($edge['node'])) {
                        $items[] = $this->clipItem($edge['node']);
                    }
                }
            }
            if ($items === [] && $failed !== []) {
                throw new TwitchUnavailable('Twitch could not look up the clips');
            }
            usort($items, fn (array $a, array $b) => $b['views'] <=> $a['views']);

            return array_slice($items, 0, self::FOLLOWED_LIST_LIMIT);
        };

        return $this->cachedPage(GqlQueries::USERS_CLIPS, ['logins' => $logins] + $variables, self::FOLLOWED_LIST_CACHE_SECONDS, $fetch, $cursor, $first);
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

    /** @return ?array{id: string, title: string, length_seconds: int, views: int, published_at: ?string, type: string, thumbnail_url: ?string, category: ?array{id: string, name: string}, recording: bool, owner: array{id: string, login: string, display_name: string, profile_image_url: ?string}} */
    public function video(string $id): ?array
    {
        $v = $this->gql->query(GqlQueries::VIDEO, ['id' => $id])['video'] ?? null;
        if (empty($v) || empty($v['owner'])) {
            return null;
        }

        return $this->videoItem($v) + ['recording' => ($v['status'] ?? null) === 'RECORDING', 'owner' => $this->user($v['owner'])];
    }

    /**
     * Chapters (category changes), parts without sound and where the seek previews are described.
     *
     * @return ?array{recording: bool, chapters: list<array{start: int, title: string}>, muted: list<array{start: int, end: int}>, previews_url: ?string}
     */
    public function videoExtras(string $id): ?array
    {
        $v = $this->gql->query(GqlQueries::VIDEO_EXTRAS, ['id' => $id])['video'] ?? null;
        if (empty($v)) {
            return null;
        }

        $chapters = [];
        foreach ($v['moments']['edges'] ?? [] as $edge) {
            $node = $edge['node'] ?? [];
            $title = (string) ($node['details']['game']['displayName'] ?? $node['description'] ?? '');
            if ($title !== '' && $title !== ($chapters[array_key_last($chapters) ?? 0]['title'] ?? null)) {
                $chapters[] = ['start' => intdiv((int) ($node['positionMilliseconds'] ?? 0), 1000), 'title' => $title];
            }
        }

        $muted = [];
        foreach ($v['muteInfo']['mutedSegmentConnection']['nodes'] ?? [] as $node) {
            $start = (int) ($node['offset'] ?? 0);
            $end = $start + (int) ($node['duration'] ?? 0);
            $last = array_key_last($muted);
            // Blocks that follow each other are one part; their edges are off by a second or two.
            if ($last !== null && $start <= $muted[$last]['end'] + 2) {
                $muted[$last]['end'] = max($muted[$last]['end'], $end);
            } elseif ($end > $start) {
                $muted[] = ['start' => $start, 'end' => $end];
            }
        }

        return [
            'recording' => ($v['status'] ?? null) === 'RECORDING',
            'chapters' => count($chapters) > 1 ? $chapters : [],
            'muted' => $muted,
            'previews_url' => $v['seekPreviewsURL'] ?? null,
        ];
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

    /** @return ?array{video_id: string, started_at: string} the running recording of a live stream, null when there is none */
    public function liveRecording(string $login): ?array
    {
        $stream = $this->gql->query(GqlQueries::LIVE_RECORDING, ['login' => strtolower($login)])['user']['stream'] ?? null;
        $id = $stream['archiveVideo']['id'] ?? null;
        $startedAt = $stream['createdAt'] ?? null;

        return is_string($id) && $id !== '' && is_string($startedAt) ? ['video_id' => $id, 'started_at' => $startedAt] : null;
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

        $clip = $this->clipItem($c);
        $clip['broadcaster']['profile_image_url'] = $c['broadcaster']['profileImageURL'] ?? null;
        $clip['replay'] = $this->clipReplay($c);

        return $clip + [
            'token' => ['value' => (string) ($token['value'] ?? ''), 'signature' => (string) ($token['signature'] ?? '')],
            'qualities' => $qualities,
        ];
    }

    /**
     * About 60 chat messages around an offset. Cursor paging needs an integrity token, so replay moves by offset.
     *
     * @return list<array{id: string, offset: int, user_id: string, login: string, name: string, color: ?string, badges: list<array{set: string, version: string}>, fragments: list<array{text: string, emote_id: ?string}>}>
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
                'user_id' => (string) ($n['commenter']['id'] ?? ''),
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

    /**
     * Where the clip is in its past broadcast. Twitch's offset is where the clip ends, not where it starts.
     *
     * @return ?array{video_id: string, start: int} null when the past broadcast is gone
     */
    private function clipReplay(array $c): ?array
    {
        $id = $c['video']['id'] ?? null;
        $end = $c['videoOffsetSeconds'] ?? null;
        if (! is_string($id) || $id === '' || ! is_numeric($end)) {
            return null;
        }

        return ['video_id' => $id, 'start' => max(0, (int) floor($end - (float) ($c['durationSeconds'] ?? 0)))];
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

    /**
     * Lowercased, each once and in a fixed order, so that the same channels share one cached list.
     *
     * @param  array<string>  $logins
     * @return list<string>
     */
    private function loginSet(array $logins): array
    {
        $logins = array_values(array_unique(array_map('strtolower', $logins)));
        sort($logins);

        return $logins;
    }

    /**
     * @param  array<string>  $values
     * @param  list<string>  $failed  set to the values whose user, or one of its USER_PARTS, Twitch could not look up
     * @return array<int, array<string, mixed>> raw user nodes, BATCH_SIZE per request
     */
    private function users(string $query, string $variable, array $values, array $variables = [], array &$failed = []): array
    {
        $all = [];
        $failed = [];
        $error = null;
        foreach (array_chunk(array_values($values), self::BATCH_SIZE) as $chunk) {
            $answer = $this->gql->answer($query, [$variable => $chunk] + $variables);
            $users = $answer['data']['users'] ?? [];
            array_push($all, ...array_values(array_filter($users)));

            foreach ($answer['errors'] ?? [] as $e) {
                // Twitch answers in the order asked, with null for a user it does not know.
                [$field, $i] = array_pad($e['path'] ?? [], 2, null);
                $part = implode('.', array_slice($e['path'] ?? [], 2));
                if ($field !== 'users' || ! isset($chunk[$i])) {
                    continue;
                }
                if (empty($users[$i])) {
                    $error ??= $e['message'] ?? 'unknown';
                    $failed[] = $chunk[$i];
                } elseif (collect(self::USER_PARTS)->contains(fn (string $p) => str_starts_with("{$part}.", "{$p}.") && data_get($users[$i], $p) === null)) {
                    // The error can name a field further down, whose failure emptied the part.
                    $failed[] = $chunk[$i];
                }
            }
        }

        // Callers read an empty answer as "no such user".
        if ($all === [] && $error !== null) {
            throw new TwitchUnavailable('Twitch GraphQL error for users: '.$error);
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
