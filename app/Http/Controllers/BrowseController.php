<?php

namespace App\Http\Controllers;

use App\Models\UserSetting;
use App\Services\Blacklist;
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

class BrowseController extends Controller
{
    private const PAGE_SIZE = 30;

    public function index(Request $request, TwitchGqlService $twitch, ImageRelay $images): Response
    {
        if ($request->query('tab') === 'live') {
            return $this->live($request, $twitch);
        }

        try {
            $page = Cache::remember('browse:top:first', 60, fn () => $twitch->topCategories(null, self::PAGE_SIZE));
            $unavailable = false;
        } catch (TwitchUnavailable) {
            $page = ['items' => [], 'cursor' => null];
            $unavailable = true;
        }

        return Inertia::render('Browse', [
            'categories' => $this->relayed($page, $images),
            'unavailable' => $unavailable,
            'tab' => 'categories',
        ]);
    }

    /** Twitch's top live channels: one capped list, blacklist applied per request, no paging. */
    private function live(Request $request, TwitchGqlService $twitch): Response
    {
        $user = $request->user();
        $languages = [];
        foreach ((array) $request->query('languages', []) as $code) {
            if (is_string($code) && in_array(strtolower($code), Twitch::LANGUAGES, true)) {
                $languages[strtolower($code)] = true;
            }
        }
        $languages = array_keys($languages);
        $tag = is_string($request->query('tag')) && trim($request->query('tag')) !== '' && mb_strlen(trim($request->query('tag'))) <= 50
            ? trim($request->query('tag'))
            : null;

        try {
            $blacklist = Blacklist::for($user);
            $items = array_values(array_map(
                StreamCardData::from(...),
                array_filter($twitch->topStreams($languages, $tag === null ? [] : [$tag]), fn (array $stream) => ! $blacklist->blocks($stream)),
            ));
            $unavailable = false;
        } catch (TwitchUnavailable) {
            $items = [];
            $unavailable = true;
        }

        return Inertia::render('Browse', [
            'tab' => 'live',
            'streams' => ['items' => $items, 'cursor' => null],
            'filters' => ['languages' => $languages, 'tag' => $tag],
            'availableLanguages' => Twitch::LANGUAGES,
            'defaultLanguages' => UserSetting::defaultFilters($user)['languages'],
            'trackedLogins' => KeptStreams::followedLogins($user),
            'unavailable' => $unavailable,
        ]);
    }

    public function more(Request $request, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        $cursor = $request->validate(['cursor' => ['required', 'string', 'max:2000']])['cursor'];

        try {
            $page = $twitch->topCategories($cursor, self::PAGE_SIZE);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        return response()->json($this->relayed($page, $images));
    }

    /**
     * @param  array{items: list<array<string, mixed>>, cursor: ?string}  $page
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    private function relayed(array $page, ImageRelay $images): array
    {
        $page['items'] = array_map(
            fn (array $item) => [...$item, 'box_art_url' => $images->url($item['box_art_url'])],
            $page['items'],
        );

        return $page;
    }
}
