<?php

namespace App\Http\Controllers;

use App\Models\TrackedChannel;
use App\Services\Blacklist;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Twitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    private const TABS = ['live', 'videos', 'clips'];

    private const VIDEO_TYPES = ['archive', 'highlight', 'upload'];

    private const VIDEO_SORTS = ['time', 'views'];

    private const CLIP_PERIODS = ['day', 'week', 'month', 'all'];

    private const PAGE_SIZE = 30;

    public function show(Request $request, string $login, TwitchGqlService $twitch, ImageRelay $images): Response|RedirectResponse
    {
        abort_unless(preg_match(Twitch::LOGIN_PATTERN, $login) === 1, 404);

        if ($login !== strtolower($login)) {
            return redirect()->route('channel.show', ['login' => strtolower($login)], 301);
        }

        try {
            $channel = $twitch->getChannel($login);
        } catch (TwitchUnavailable) {
            abort(503);
        }

        abort_if($channel === null, 404);

        $channel['profile_image_url'] = $images->url($channel['profile_image_url']);

        $requested = $request->query('tab');
        $tab = is_string($requested) && in_array($requested, self::TABS, true)
            ? $requested
            : ($channel['stream'] !== null ? 'live' : 'videos');

        $lists = [];
        if ($tab === 'videos') {
            $filters = $this->videoFilters($request);
            $lists['videoFilters'] = $filters;
            [$lists['videos'], $lists['tabUnavailable']] = $this->listOrEmpty(fn () => $this->videoPage($login, $filters, null, $twitch, $images));
        } elseif ($tab === 'clips') {
            $filters = $this->clipFilters($request);
            $lists['clipFilters'] = $filters;
            [$lists['clips'], $lists['tabUnavailable']] = $this->listOrEmpty(fn () => $this->clipPage($login, $filters, null, $twitch, $images));
        }

        return Inertia::render('Channel', [
            'channel' => $channel,
            'tab' => $tab,
            ...$lists,
            'tracked' => TrackedChannel::ownedBy($request->user())
                ->where('user_login', $channel['login'])
                ->where('is_active', true)
                ->exists(),
            'blacklistRuleId' => Blacklist::for($request->user())->channelRule($channel['login'])?->id,
            'twitchUrl' => Twitch::channelUrl($channel['login']),
        ]);
    }

    public function moreVideos(Request $request, string $login, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        abort_unless(preg_match(Twitch::LOGIN_PATTERN, $login) === 1, 404);

        try {
            return response()->json($this->videoPage(strtolower($login), $this->videoFilters($request), $this->cursor($request), $twitch, $images));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }

    public function moreClips(Request $request, string $login, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        abort_unless(preg_match(Twitch::LOGIN_PATTERN, $login) === 1, 404);

        try {
            return response()->json($this->clipPage(strtolower($login), $this->clipFilters($request), $this->cursor($request), $twitch, $images));
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }

    public function search(Request $request): RedirectResponse
    {
        $login = trim((string) $request->query('login', ''));

        if (preg_match(Twitch::LOGIN_PATTERN, $login) !== 1) {
            return back()->withErrors(['login' => 'Not a Twitch channel name.']);
        }

        return redirect()->route('channel.show', ['login' => strtolower($login)]);
    }

    /** @return array{type: string, sort: string} */
    private function videoFilters(Request $request): array
    {
        $type = $request->query('type');
        $sort = $request->query('sort');

        return [
            'type' => is_string($type) && in_array($type, self::VIDEO_TYPES, true) ? $type : 'archive',
            'sort' => is_string($sort) && in_array($sort, self::VIDEO_SORTS, true) ? $sort : 'time',
        ];
    }

    /** @return array{period: string} */
    private function clipFilters(Request $request): array
    {
        $period = $request->query('period');

        return ['period' => is_string($period) && in_array($period, self::CLIP_PERIODS, true) ? $period : 'week'];
    }

    private function cursor(Request $request): ?string
    {
        $cursor = $request->query('cursor');

        return is_string($cursor) && $cursor !== '' && strlen($cursor) <= 2000 ? $cursor : null;
    }

    /**
     * @param  \Closure(): array{items: list<array<string, mixed>>, cursor: ?string}  $load
     * @return array{0: array{items: list<array<string, mixed>>, cursor: ?string}, 1: bool}
     */
    private function listOrEmpty(\Closure $load): array
    {
        try {
            return [$load(), false];
        } catch (TwitchUnavailable) {
            return [['items' => [], 'cursor' => null], true];
        }
    }

    /** @param array{type: string, sort: string} $filters */
    private function videoPage(string $login, array $filters, ?string $cursor, TwitchGqlService $twitch, ImageRelay $images): array
    {
        // Twitch pages are shared by all accounts, so they are cached raw; images are relayed after the cache.
        $page = Cache::remember(
            'channel:videos:'.sha1(json_encode([$login, $filters, $cursor])),
            60,
            fn () => $twitch->channelVideos($login, $filters['type'], $filters['sort'], $cursor, self::PAGE_SIZE),
        );

        return $this->relayThumbnails($page, $images);
    }

    /** @param array{period: string} $filters */
    private function clipPage(string $login, array $filters, ?string $cursor, TwitchGqlService $twitch, ImageRelay $images): array
    {
        $page = Cache::remember(
            'channel:clips:'.sha1(json_encode([$login, $filters, $cursor])),
            60,
            fn () => $twitch->channelClips($login, $filters['period'], $cursor, self::PAGE_SIZE),
        );

        return $this->relayThumbnails($page, $images);
    }

    private function relayThumbnails(array $page, ImageRelay $images): array
    {
        $page['items'] = array_map(fn (array $item) => [...$item, 'thumbnail_url' => $images->url($item['thumbnail_url'] ?? null)], $page['items']);

        return $page;
    }
}
