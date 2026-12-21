<?php

namespace App\Http\Controllers;

use App\Services\Blacklist;
use App\Services\Browse\FilteredPager;
use App\Services\Browse\StreamCardData;
use App\Services\Radar\KeptStreams;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Twitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class SearchController extends Controller
{
    private const MAX_QUERY = 100;

    private const SECTIONS = ['streams', 'channels', 'categories'];

    /** Items per page: the slice size every list is served in. */
    private const PAGE_SIZE = ['streams' => 30, 'channels' => 30, 'categories' => 30];

    public function __construct(
        private readonly TwitchGqlService $twitch,
        private readonly ImageRelay $images,
        private readonly FilteredPager $pager,
    ) {}

    public function index(Request $request): Response
    {
        $q = $this->query($request);
        $blacklist = Blacklist::for($request->user());

        $props = ['q' => $q, 'exactChannel' => $q === '' ? null : $this->exactChannel($q), 'trackedLogins' => KeptStreams::followedLogins($request->user())];
        foreach (self::SECTIONS as $section) {
            try {
                $props[$section] = [...$this->section($section, $q, null, $blacklist), 'unavailable' => false];
            } catch (TwitchUnavailable) {
                $props[$section] = ['items' => [], 'cursor' => null, 'unavailable' => true];
            }
        }

        return Inertia::render('Search', $props);
    }

    public function more(Request $request): JsonResponse
    {
        $input = $request->validate([
            'section' => ['required', 'in:'.implode(',', self::SECTIONS)],
            'cursor' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $page = $this->section($input['section'], $this->query($request), $input['cursor'], Blacklist::for($request->user()));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        return response()->json($page);
    }

    private function query(Request $request): string
    {
        $q = $request->query('q');

        return is_string($q) ? mb_substr(trim($q), 0, self::MAX_QUERY) : '';
    }

    /**
     * One section's page. Raw Twitch pages are cached and shared by all accounts;
     * the blacklist is applied after the cache. Channels go through FilteredPager
     * too, so a page of mostly blocked channels is still filled.
     *
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    private function section(string $section, string $q, ?string $cursor, Blacklist $blacklist): array
    {
        if ($q === '') {
            return ['items' => [], 'cursor' => null];
        }

        $fetch = fn (?string $after) => Cache::remember(
            'search:'.sha1(json_encode([$section, mb_strtolower($q), $after])),
            30,
            fn () => match ($section) {
                'channels' => $this->twitch->searchChannels($q, $after),
                'categories' => $this->twitch->searchCategoriesPage($q, $after),
                'streams' => $this->twitch->searchStreams($q, $after, self::PAGE_SIZE['streams']),
            },
        );

        return match ($section) {
            'channels' => $this->relayed(
                $this->pager->page($fetch, fn (array $c) => ! $blacklist->blocksChannel($c['login']), $cursor, self::PAGE_SIZE['channels']),
                'profile_image_url',
            ),
            'categories' => $this->relayed($fetch($cursor), 'box_art_url'),
            'streams' => $this->streams($this->pager->page($fetch, fn (array $s) => ! $blacklist->blocks($s), $cursor, self::PAGE_SIZE['streams'])),
        };
    }

    /**
     * @param  array{items: list<array<string, mixed>>, cursor: ?string}  $page
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    private function relayed(array $page, string $imageKey): array
    {
        $page['items'] = array_map(fn (array $item) => [...$item, $imageKey => $this->images->url($item[$imageKey] ?? null)], $page['items']);

        return $page;
    }

    /**
     * @param  array{items: list<array<string, mixed>>, cursor: ?string}  $page
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    private function streams(array $page): array
    {
        $page['items'] = array_map(StreamCardData::from(...), $page['items']);

        return $page;
    }

    /** @return ?array{login: string, display_name: string} */
    private function exactChannel(string $q): ?array
    {
        if (preg_match(Twitch::LOGIN_PATTERN, $q) !== 1) {
            return null;
        }

        try {
            $users = Cache::remember('search:user:'.strtolower($q), 30, fn () => $this->twitch->getUsers([strtolower($q)]));
        } catch (TwitchUnavailable) {
            return null;
        }

        $user = $users[0] ?? null;

        return $user === null ? null : ['login' => $user['login'], 'display_name' => $user['display_name']];
    }
}
