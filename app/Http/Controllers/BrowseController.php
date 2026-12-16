<?php

namespace App\Http\Controllers;

use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class BrowseController extends Controller
{
    private const PAGE_SIZE = 30;

    public function index(TwitchGqlService $twitch, ImageRelay $images): Response
    {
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
