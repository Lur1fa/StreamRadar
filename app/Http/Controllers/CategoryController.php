<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\UserSetting;
use App\Services\Blacklist;
use App\Services\Browse\FilteredPager;
use App\Services\Browse\StreamCardData;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\SettingValue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    private const PAGE_SIZE = 30;

    /** Language codes the filter offers: the ones the app has flags for, plus Twitch's "asl". */
    private const LANGUAGES = [
        'ar', 'asl', 'bg', 'ca', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'he', 'hi', 'hr', 'hu', 'id',
        'it', 'ja', 'ko', 'lt', 'lv', 'ms', 'nl', 'no', 'pl', 'pt', 'ro', 'ru', 'sk', 'sl', 'sr', 'sv', 'th', 'tl',
        'tr', 'uk', 'vi', 'zh',
    ];

    public function __construct(
        private readonly TwitchGqlService $twitch,
        private readonly ImageRelay $images,
        private readonly FilteredPager $pager,
    ) {}

    public function show(Request $request, string $slug): Response
    {
        $user = $request->user();
        $name = $this->name($request);
        $category = $this->findCategory($slug, $name);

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

        $tracked = Category::ownedBy($user)->where('twitch_id', $category['id'])->first(['id']);

        return Inertia::render('Category', [
            'category' => [...$category, 'box_art_url' => $this->images->url($category['box_art_url'])],
            'streams' => $streams,
            'filters' => ['languages' => $languages, 'tag' => $tag],
            'availableLanguages' => self::LANGUAGES,
            'tracked' => $tracked !== null,
            'trackedId' => $tracked?->id,
            'unavailable' => $unavailable,
        ]);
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

    /** @return array{id: string, name: string, slug: string, viewers: int, followers: int, box_art_url: ?string} */
    private function findCategory(string $slug, ?string $name): array
    {
        try {
            $category = Cache::remember(
                'category:meta:'.sha1($slug.'|'.$name),
                60,
                fn () => $this->twitch->category($slug, $name) ?? false,
            );
        } catch (TwitchUnavailable) {
            abort(503, 'Twitch is not answering right now.');
        }

        return $category ?: abort(404);
    }

    /**
     * @param  list<string>  $languages
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    private function streams(string $id, array $languages, ?string $tag, ?string $cursor, Blacklist $blacklist): array
    {
        $sorted = $languages;
        sort($sorted);

        // Twitch pages are shared by all accounts; the blacklist is applied after the cache.
        $fetch = fn (?string $after) => Cache::remember(
            'category:streams:'.sha1(json_encode([$id, $sorted, $tag, $after])),
            30,
            fn () => $this->twitch->categoryStreams($id, $languages, $tag === null ? [] : [$tag], $after, self::PAGE_SIZE),
        );

        $page = $this->pager->page($fetch, fn (array $stream) => ! $blacklist->blocks($stream), $cursor, self::PAGE_SIZE);
        $page['items'] = array_map(StreamCardData::from(...), $page['items']);

        return $page;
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

        return array_keys($codes);
    }

    /** @return list<string> */
    private function defaultLanguages($user): array
    {
        $stored = SettingValue::decodeList(UserSetting::get($user, 'global_languages', '[]'));

        return array_values(array_filter(
            array_map(fn ($c) => strtolower((string) $c), $stored),
            fn (string $c) => preg_match('/^[a-z]{2,3}$/', $c) === 1,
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
