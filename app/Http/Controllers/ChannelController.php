<?php

namespace App\Http\Controllers;

use App\Models\TrackedChannel;
use App\Models\User;
use App\Models\WatchPosition;
use App\Services\Blacklist;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Twitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Support\Header;

class ChannelController extends Controller
{
    private const TABS = ['home', 'about', 'schedule', 'videos', 'clips'];

    private const HOME_ROW_SIZE = 6;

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

        // A full visit looks the channel up first (404 or 503 before anything else). A partial reload
        // (the deferred About or Home rows, the blacklist rule) resolves only the props it asks for,
        // so it makes no channel request unless it asks for `channel`.
        $partial = $request->header(Header::PARTIAL_COMPONENT) === 'Channel';
        $channel = $partial ? null : $this->channel($login, $twitch, $images);

        $requested = $request->query('tab');
        // `live` was the old default tab; its bookmarks open Home.
        $tab = is_string($requested) && in_array($requested, self::TABS, true) ? $requested : 'home';

        $lists = [];
        if ($tab === 'home') {
            // Deferred, like About: the player renders without waiting for Twitch.
            $lists['recentVideos'] = Inertia::defer(fn () => $this->homeRow(fn () => $this->withProgress($twitch->channelVideos($login, 'archive', 'time', null, self::HOME_ROW_SIZE), $request->user()), $images), 'home');
            $lists['popularClips'] = Inertia::defer(fn () => $this->homeRow(fn () => $twitch->channelClips($login, 'week', null, self::HOME_ROW_SIZE), $images), 'home');
        } elseif ($tab === 'videos') {
            $filters = $this->videoFilters($request);
            $lists['videoFilters'] = $filters;
            $lists += $this->lazyList('videos', fn () => $this->withProgress($this->videoPage($login, $filters, null, $twitch, $images), $request->user()));
        } elseif ($tab === 'clips') {
            $filters = $this->clipFilters($request);
            $lists['clipFilters'] = $filters;
            $lists += $this->lazyList('clips', fn () => $this->clipPage($login, $filters, null, $twitch, $images));
        }

        return Inertia::render('Channel', [
            'channel' => fn () => $channel ?? $this->channel($login, $twitch, $images),
            'tab' => $tab,
            ...$lists,
            // Loaded after the first render, so a slow Twitch never holds up the player.
            'about' => Inertia::defer(fn () => $this->about($login, $twitch, $images), 'about'),
            // $login is the channel's login: the route only gets here lowercased, as Twitch keeps it.
            'tracked' => fn () => TrackedChannel::ownedBy($request->user())
                ->where('user_login', $login)
                ->where('is_active', true)
                ->exists(),
            'blacklistRuleId' => fn () => Blacklist::for($request->user())->channelRule($login)?->id,
            'twitchUrl' => Twitch::channelUrl($login),
        ]);
    }

    public function moreVideos(Request $request, string $login, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        abort_unless(preg_match(Twitch::LOGIN_PATTERN, $login) === 1, 404);

        try {
            return response()->json($this->withProgress($this->videoPage(strtolower($login), $this->videoFilters($request), $this->cursor($request), $twitch, $images), $request->user()));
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

    /** The channel with its avatar relayed; 404 when Twitch does not know it, 503 when Twitch fails. */
    private function channel(string $login, TwitchGqlService $twitch, ImageRelay $images): array
    {
        try {
            $channel = $twitch->getChannel($login);
        } catch (TwitchUnavailable) {
            abort(503);
        }

        abort_if($channel === null, 404);

        $channel['profile_image_url'] = $images->url($channel['profile_image_url']);

        return $channel;
    }

    /**
     * Description, panels, socials and schedule; null when Twitch fails, so the rest of the page still renders.
     * The service caches it for all accounts; panel images are relayed here, at response time.
     */
    private function about(string $login, TwitchGqlService $twitch, ImageRelay $images): ?array
    {
        try {
            $about = $twitch->channelAbout($login);
        } catch (TwitchUnavailable) {
            return null;
        }
        if ($about === null) {
            return null;
        }

        $about['panels'] = array_map(fn (array $panel) => [...$panel, 'image_url' => $images->url($panel['image_url'])], $about['panels']);

        return $about;
    }

    /**
     * A Home row's items, relayed; null when Twitch fails, so the rest of Home still renders.
     *
     * @param  \Closure(): array{items: list<array<string, mixed>>, cursor: ?string}  $load
     * @return ?list<array<string, mixed>>
     */
    private function homeRow(\Closure $load, ImageRelay $images): ?array
    {
        try {
            return $this->relayThumbnails($load(), $images)['items'];
        } catch (TwitchUnavailable) {
            return null;
        }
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
     * The tab's list and its unavailable flag as props that load the list (once) only when sent.
     *
     * @param  \Closure(): array{items: list<array<string, mixed>>, cursor: ?string}  $load
     * @return array<string, \Closure>
     */
    private function lazyList(string $name, \Closure $load): array
    {
        $result = null;
        $once = function () use (&$result, $load) {
            return $result ??= $this->listOrEmpty($load);
        };

        return [$name => fn () => $once()[0], 'tabUnavailable' => fn () => $once()[1]];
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
        // The service caches the list, shared by all accounts; images are relayed after.
        $page = $twitch->channelVideos($login, $filters['type'], $filters['sort'], $cursor, self::PAGE_SIZE);

        return $this->relayThumbnails($page, $images);
    }

    /** @param array{period: string} $filters */
    private function clipPage(string $login, array $filters, ?string $cursor, TwitchGqlService $twitch, ImageRelay $images): array
    {
        $page = $twitch->channelClips($login, $filters['period'], $cursor, self::PAGE_SIZE);

        return $this->relayThumbnails($page, $images);
    }

    /** Adds how far the account is in each video (0 to 1, null when not started). */
    private function withProgress(array $page, User $user): array
    {
        $progress = WatchPosition::progress($user, array_column($page['items'], 'id'));
        $page['items'] = array_map(fn (array $item) => [...$item, 'progress' => $progress[$item['id']] ?? null], $page['items']);

        return $page;
    }

    private function relayThumbnails(array $page, ImageRelay $images): array
    {
        $page['items'] = array_map(fn (array $item) => [...$item, 'thumbnail_url' => $images->url($item['thumbnail_url'] ?? null)], $page['items']);

        return $page;
    }
}
