<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Stream;
use App\Models\TagFilter;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Blacklist;
use App\Services\Browse\FilteredPager;
use App\Services\Browse\StreamCardData;
use App\Services\Radar\KeptStreams;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\SettingValue;
use App\Support\Twitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    private const PAGE_SIZE = 30;

    private const TABS = ['streams', 'clips'];

    private const CLIP_PERIODS = ['day', 'week', 'month', 'all'];

    public function __construct(
        private readonly TwitchGqlService $twitch,
        private readonly ImageRelay $images,
        private readonly FilteredPager $pager,
    ) {}

    public function show(Request $request, string $slug): Response
    {
        $user = $request->user();
        $name = $this->name($request);
        $tab = $this->tab($request);

        $twitchDown = false;
        try {
            $category = $this->lookupCategory($slug, $name);
        } catch (TwitchUnavailable) {
            $category = null;
            $twitchDown = true;
        }

        if ($category !== null) {
            $tracked = Category::ownedBy($user)->where('twitch_id', $category['id'])->first();
            $header = [...$category, 'box_art_url' => $this->images->url($category['box_art_url'])];
        } else {
            // Twitch is down or no longer knows the category: a followed one is still the radar's to manage.
            $tracked = $this->followedBySlug($user, $slug, $name);
            if ($tracked === null) {
                return $twitchDown ? $this->unavailablePage($slug, $name, $request, $tab) : abort(404);
            }
            $header = $this->storedHeader($tracked, $slug);
        }

        $common = [
            'category' => $header,
            'tab' => $tab,
            'followed' => $tracked === null ? null : $this->followed($tracked),
            // The header comes from the stored follow, without Twitch's viewer and follower counts.
            'fromRadar' => $category === null,
        ];

        if ($tab === 'clips') {
            $filters = $this->clipFilters($request);
            [$clips, $unavailable] = $this->fromTwitch($twitchDown, fn () => $this->clips($header['id'], $filters['period'], null, Blacklist::for($user)));

            return Inertia::render('Category', [
                ...$common,
                'clips' => $clips,
                'clipFilters' => $filters,
                'unavailable' => $unavailable,
            ]);
        }

        // "Your matches" is the radar's list for this category; "All live" is Twitch's own list.
        $view = $this->view($request, $tracked !== null);
        if ($view === 'matches') {
            return Inertia::render('Category', [
                ...$common,
                'view' => 'matches',
                'matches' => $this->matches($request, $tracked),
                'tagFilters' => TagFilter::ownedBy($user)->orderBy('tag')->get(),
                'availableTags' => Category::tagsFor($user),
                'globalFilters' => UserSetting::defaultFilters($user),
                'unavailable' => false,
            ]);
        }

        $languages = $request->has('languages')
            ? $this->languages($request)
            : $this->defaultLanguages($user);
        $tag = $this->tag($request);

        [$streams, $unavailable] = $this->fromTwitch($twitchDown, fn () => $this->streams($header['id'], $languages, $tag, null, Blacklist::for($user)));

        return Inertia::render('Category', [
            ...$common,
            'view' => 'live',
            'matches' => null,
            'tagFilters' => $tracked === null ? [] : TagFilter::ownedBy($user)->orderBy('tag')->get(),
            'availableTags' => $tracked === null ? [] : Category::tagsFor($user),
            'globalFilters' => $tracked === null ? null : UserSetting::defaultFilters($user),
            'streams' => $streams,
            'filters' => ['languages' => $languages, 'tag' => $tag],
            'availableLanguages' => Twitch::LANGUAGES,
            'unavailable' => $unavailable,
        ]);
    }

    /**
     * A first page from Twitch, or an empty one flagged unavailable. Once the
     * category lookup has failed, Twitch is not asked again.
     *
     * @param  \Closure(): array{items: list<array<string, mixed>>, cursor: ?string}  $fetch
     * @return array{0: array{items: list<array<string, mixed>>, cursor: ?string}, 1: bool}
     */
    private function fromTwitch(bool $twitchDown, \Closure $fetch): array
    {
        if (! $twitchDown) {
            try {
                return [$fetch(), false];
            } catch (TwitchUnavailable) {
            }
        }

        return [['items' => [], 'cursor' => null], true];
    }

    /**
     * The account's follow this page is about, by the exact name the tile link carries (any case), else by the
     * route slug. A slug with no letters or digits (every name without Latin letters routes as "-") tells no
     * category apart, so only the name counts then.
     */
    private function followedBySlug(User $user, string $slug, ?string $name): ?Category
    {
        $follows = Category::ownedBy($user)->orderBy('id')->get();

        if ($name !== null) {
            $lower = mb_strtolower($name);
            if ($byName = $follows->first(fn (Category $c) => mb_strtolower($c->name) === $lower)) {
                return $byName;
            }
        }

        if (trim($slug, '-') === '') {
            return null;
        }

        return $follows->first(fn (Category $c) => Category::routeSlug($c->name) === $slug);
    }

    /** @return array{id: string, name: string, slug: string, viewers: null, followers: null, box_art_url: ?string} */
    private function storedHeader(Category $category, string $slug): array
    {
        return [
            'id' => (string) $category->twitch_id,
            'name' => $category->name,
            'slug' => $slug,
            'viewers' => null,
            'followers' => null,
            'box_art_url' => $this->images->url($category->getAttribute('box_art_url')),
        ];
    }

    /** @return array<string, mixed> what the Filters panel edits */
    private function followed(Category $category): array
    {
        return [
            'id' => $category->id,
            'is_active' => (bool) $category->is_active,
            'notifications_enabled' => (bool) $category->notifications_enabled,
            'filter_source' => $category->effectiveFilterSource(),
            'min_viewers' => $category->min_viewers,
            'min_avg_viewers' => $category->min_avg_viewers,
            'languages' => $category->languages ?? [],
            'keywords' => $category->keywords ?? [],
            'tags' => $category->tags ?? [],
        ];
    }

    /** matches (the default) or live; matches needs a followed category. */
    private function view(Request $request, bool $followed): string
    {
        $view = $request->query('view');
        if (! $followed) {
            return 'live';
        }

        return $view === 'live' ? 'live' : 'matches';
    }

    /** @return array<string, mixed> */
    private function matches(Request $request, Category $category): array
    {
        $user = $request->user();
        $filters = $request->only(['lang', 'min_viewers', 'hide_mature', 'search', 'sort']);

        // A paused category keeps nothing; it says so instead of showing a stale list.
        $streams = $category->is_active
            ? KeptStreams::query($user, $filters + ['category_id' => $category->id])->get()
            : collect();

        return [
            'items' => $streams,
            'paused' => ! $category->is_active,
            'trackedLogins' => KeptStreams::followedLogins($user),
            'languages' => Stream::ownedBy($user)->where('category_id', $category->id)->whereNotNull('language')
                ->distinct()->pluck('language')->sort()->values(),
            'filters' => [
                'sort' => (string) $request->string('sort', 'viewers_desc'),
                'search' => $request->input('search'),
                'lang' => $request->input('lang'),
                'min_viewers' => $request->input('min_viewers'),
                'hide_mature' => $request->input('hide_mature'),
            ],
        ];
    }

    public function moreClips(Request $request, string $slug): JsonResponse
    {
        $cursor = $request->validate(['cursor' => ['required', 'string', 'max:2000']])['cursor'];

        try {
            $id = $this->pagedCategoryId($request, $slug);
            $page = $this->clips($id, $this->clipFilters($request)['period'], $cursor, Blacklist::for($request->user()));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        return response()->json($page);
    }

    public function more(Request $request, string $slug): JsonResponse
    {
        $cursor = $request->validate(['cursor' => ['required', 'string', 'max:2000']])['cursor'];

        try {
            $id = $this->pagedCategoryId($request, $slug);
            $page = $this->streams($id, $this->languages($request), $this->tag($request), $cursor, Blacklist::for($request->user()));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        return response()->json($page);
    }

    /** The category lookup itself failed: render the page in its unavailable state so it can offer Retry. */
    private function unavailablePage(string $slug, ?string $name, Request $request, string $tab): Response
    {
        $empty = ['items' => [], 'cursor' => null];
        $props = ['category' => null, 'slug' => $slug, 'name' => $name, 'tab' => $tab, 'followed' => null, 'fromRadar' => false, 'view' => 'live', 'matches' => null, 'tagFilters' => [], 'availableTags' => [], 'globalFilters' => null, 'unavailable' => true];

        if ($tab === 'clips') {
            return Inertia::render('Category', [...$props, 'clips' => $empty, 'clipFilters' => $this->clipFilters($request)]);
        }

        $languages = $request->has('languages') ? $this->languages($request) : $this->defaultLanguages($request->user());

        return Inertia::render('Category', [
            ...$props,
            'streams' => $empty,
            'filters' => ['languages' => $languages, 'tag' => $this->tag($request)],
            'availableLanguages' => Twitch::LANGUAGES,
        ]);
    }

    /**
     * The Twitch id a Load more continues: Twitch's category, else the account's own follow by its stored id (as
     * the first page lists it), else a 404. A Twitch outage still throws, so the client can retry.
     */
    private function pagedCategoryId(Request $request, string $slug): string
    {
        $name = $this->name($request);
        $category = $this->lookupCategory($slug, $name);
        if ($category !== null) {
            return $category['id'];
        }

        $followed = $this->followedBySlug($request->user(), $slug, $name) ?? abort(404);

        return (string) $followed->twitch_id;
    }

    /**
     * Twitch's category by slug (or name), or null when Twitch knows none.
     *
     * @return array{id: string, name: string, slug: string, viewers: int, followers: int, box_art_url: ?string}|null
     */
    private function lookupCategory(string $slug, ?string $name): ?array
    {
        $category = Cache::remember(
            'category:meta:'.sha1($slug.'|'.$name),
            60,
            fn () => $this->twitch->category($slug, $name) ?? false,
        );

        return $category ?: null;
    }

    /**
     * @param  list<string>  $languages
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    private function streams(string $id, array $languages, ?string $tag, ?string $cursor, Blacklist $blacklist): array
    {
        // The service caches the list (shared by all accounts, one copy for the offset slices); the blacklist is applied after.
        $fetch = fn (?string $after) => $this->twitch->categoryStreams($id, $languages, $tag === null ? [] : [$tag], $after, self::PAGE_SIZE);

        $page = $this->pager->page($fetch, fn (array $stream) => ! $blacklist->blocks($stream), $cursor, self::PAGE_SIZE);
        $page['items'] = array_map(StreamCardData::from(...), $page['items']);

        return $page;
    }

    /** @return array{items: list<array<string, mixed>>, cursor: ?string} */
    private function clips(string $id, string $period, ?string $cursor, Blacklist $blacklist): array
    {
        // The service caches the list for all accounts; relaying and the blacklist come after.
        $fetch = fn (?string $after) => $this->twitch->categoryClips($id, $period, $after, self::PAGE_SIZE);

        $keep = fn (array $clip) => ! $blacklist->blocks([
            'user_login' => $clip['broadcaster']['login'],
            'title' => $clip['title'],
            'tags' => [],
        ]);

        $page = $this->pager->page($fetch, $keep, $cursor, self::PAGE_SIZE);
        $page['items'] = array_map(fn (array $clip) => [...$clip, 'thumbnail_url' => $this->images->url($clip['thumbnail_url'] ?? null)], $page['items']);

        return $page;
    }

    private function tab(Request $request): string
    {
        $tab = $request->query('tab');

        return is_string($tab) && in_array($tab, self::TABS, true) ? $tab : 'streams';
    }

    /** @return array{period: string} */
    private function clipFilters(Request $request): array
    {
        $period = $request->query('period');

        return ['period' => is_string($period) && in_array($period, self::CLIP_PERIODS, true) ? $period : 'week'];
    }

    private function name(Request $request): ?string
    {
        $name = $request->query('name');

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 255) : null;
    }

    /** @return list<string> lower-case codes, valid ones only */
    private function languages(Request $request): array
    {
        $codes = [];
        foreach ((array) $request->query('languages', []) as $code) {
            if (is_string($code) && preg_match('/^[a-z]{2,3}$/i', $code)) {
                $codes[strtolower($code)] = true;
            }
        }

        return array_values(array_intersect(array_keys($codes), Twitch::LANGUAGES));
    }

    /** @return list<string> */
    private function defaultLanguages(User $user): array
    {
        $stored = SettingValue::decodeList(UserSetting::get($user, 'global_languages', '[]'));

        return array_values(array_filter(
            array_map(fn ($c) => strtolower((string) $c), $stored),
            fn (string $c) => in_array($c, Twitch::LANGUAGES, true),
        ));
    }

    private function tag(Request $request): ?string
    {
        $tag = $request->query('tag');
        if (! is_string($tag)) {
            return null;
        }
        $tag = trim($tag);

        return $tag !== '' && mb_strlen($tag) <= 50 ? $tag : null;
    }
}
