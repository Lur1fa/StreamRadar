<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Stream;
use App\Models\TagFilter;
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
        try {
            $category = $this->findCategory($slug, $name);
        } catch (TwitchUnavailable) {
            return $this->unavailablePage($slug, $name, $request, $tab);
        }

        $tracked = Category::ownedBy($user)->where('twitch_id', $category['id'])->first();
        $common = [
            'category' => [...$category, 'box_art_url' => $this->images->url($category['box_art_url'])],
            'tab' => $tab,
            'tracked' => $tracked !== null,
            'trackedId' => $tracked?->id,
            'followed' => $tracked === null ? null : $this->followed($tracked),
        ];

        if ($tab === 'clips') {
            $filters = $this->clipFilters($request);
            try {
                $clips = $this->clips($category['id'], $filters['period'], null, Blacklist::for($user));
                $unavailable = false;
            } catch (TwitchUnavailable) {
                $clips = ['items' => [], 'cursor' => null];
                $unavailable = true;
            }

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
                'availableTags' => $this->followedTags($user),
                'globalFilters' => UserSetting::defaultFilters($user),
                'unavailable' => false,
            ]);
        }

        $languages = $request->has('languages')
            ? $this->languages($request)
            : $this->defaultLanguages($user);
        $tag = $this->tag($request);

        try {
            $streams = $this->streams($category['id'], $languages, $tag, null, Blacklist::for($user));
            $unavailable = false;
        } catch (TwitchUnavailable) {
            $streams = ['items' => [], 'cursor' => null];
            $unavailable = true;
        }

        return Inertia::render('Category', [
            ...$common,
            'view' => 'live',
            'matches' => null,
            'tagFilters' => $tracked === null ? [] : TagFilter::ownedBy($user)->orderBy('tag')->get(),
            'availableTags' => $tracked === null ? [] : $this->followedTags($user),
            'globalFilters' => $tracked === null ? null : UserSetting::defaultFilters($user),
            'streams' => $streams,
            'filters' => ['languages' => $languages, 'tag' => $tag],
            'availableLanguages' => Twitch::LANGUAGES,
            'unavailable' => $unavailable,
        ]);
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

    /** @return list<string> every tag used by the account's followed categories */
    private function followedTags($user): array
    {
        return Category::ownedBy($user)->pluck('tags')->flatten()->filter(fn ($t) => is_string($t) && $t !== '')->unique()->sort()->values()->all();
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
            $category = $this->findCategory($slug, $this->name($request));
            $page = $this->clips($category['id'], $this->clipFilters($request)['period'], $cursor, Blacklist::for($request->user()));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        return response()->json($page);
    }

    public function more(Request $request, string $slug): JsonResponse
    {
        $cursor = $request->validate(['cursor' => ['required', 'string', 'max:2000']])['cursor'];

        try {
            $category = $this->findCategory($slug, $this->name($request));
            $page = $this->streams($category['id'], $this->languages($request), $this->tag($request), $cursor, Blacklist::for($request->user()));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        return response()->json($page);
    }

    /** The category lookup itself failed: render the page in its unavailable state so it can offer Retry. */
    private function unavailablePage(string $slug, ?string $name, Request $request, string $tab): Response
    {
        $empty = ['items' => [], 'cursor' => null];
        $props = ['category' => null, 'slug' => $slug, 'name' => $name, 'tab' => $tab, 'tracked' => false, 'trackedId' => null, 'followed' => null, 'view' => 'live', 'matches' => null, 'tagFilters' => [], 'availableTags' => [], 'globalFilters' => null, 'unavailable' => true];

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

    /** @return array{id: string, name: string, slug: string, viewers: int, followers: int, box_art_url: ?string} */
    private function findCategory(string $slug, ?string $name): array
    {
        $category = Cache::remember(
            'category:meta:'.sha1($slug.'|'.$name),
            60,
            fn () => $this->twitch->category($slug, $name) ?? false,
        );

        return $category ?: abort(404);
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
    private function defaultLanguages($user): array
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
