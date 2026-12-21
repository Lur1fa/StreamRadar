<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\Browse\StreamCardData;
use App\Services\Radar\KeptStreams;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class FollowingController extends Controller
{
    /** The Live tab: followed channels that are streaming now, plus the ones that are not. */
    public function index(Request $request, TwitchGqlService $twitch, ImageRelay $images): Response
    {
        $channels = TrackedChannel::ownedBy($request->user())->where('is_active', true)->get();
        ['cards' => $cards, 'unavailable' => $unavailable] = $this->liveCards($request->user(), $channels, $twitch);

        $liveLogins = array_map(fn (array $c) => strtolower($c['user_login'] ?? ''), $cards);

        $offline = $channels
            ->reject(fn (TrackedChannel $c) => in_array(strtolower($c->user_login), $liveLogins, true))
            ->sortBy(fn (TrackedChannel $c) => mb_strtolower($c->user_name ?: $c->user_login))
            ->map(fn (TrackedChannel $c) => [
                'login' => $c->user_login,
                'display_name' => $c->user_name ?: $c->user_login,
                'profile_image_url' => $images->url($c->getAttribute('profile_image_url')),
            ])
            ->values()
            ->all();

        return Inertia::render('Following', [
            'tab' => 'live',
            'live' => array_map(StreamCardData::from(...), $cards),
            'offline' => $offline,
            'unavailable' => $unavailable,
        ]);
    }

    /** The Channels tab: every followed channel, live or offline, active or paused. */
    public function channels(Request $request, TwitchGqlService $twitch, ImageRelay $images): Response
    {
        $all = TrackedChannel::ownedBy($request->user())->get();
        ['cards' => $cards, 'unavailable' => $unavailable] = $this->liveCards($request->user(), $all->where('is_active', true), $twitch);

        $liveLogins = array_map(fn (array $c) => strtolower($c['user_login'] ?? ''), $cards);

        $channels = $all
            ->sortBy(fn (TrackedChannel $c) => mb_strtolower($c->user_name ?: $c->user_login))
            ->map(fn (TrackedChannel $c) => [
                'id' => $c->id,
                'login' => $c->user_login,
                'display_name' => $c->user_name ?: $c->user_login,
                'profile_image_url' => $images->url($c->getAttribute('profile_image_url')),
                'is_active' => (bool) $c->is_active,
                'is_live' => in_array(strtolower($c->user_login), $liveLogins, true),
            ])
            ->values()
            ->all();

        return Inertia::render('Following', [
            'tab' => 'channels',
            'channels' => $channels,
            'unavailable' => $unavailable,
        ]);
    }

    /** The Categories tab: followed categories with how many kept streams each has now. */
    public function categories(Request $request, ImageRelay $images): Response
    {
        $user = $request->user();
        $counts = KeptStreams::countsByCategory($user);

        $categories = Category::ownedBy($user)->get()
            ->sort(fn (Category $a, Category $b) => [! $a->is_active, mb_strtolower($a->name)] <=> [! $b->is_active, mb_strtolower($b->name)])
            ->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'slug' => $this->routeSlug($c->name),
                'box_art_url' => $images->url($c->getAttribute('box_art_url')),
                'is_active' => (bool) $c->is_active,
                'matches' => $counts[$c->id] ?? 0,
            ])
            ->values()
            ->all();

        return Inertia::render('FollowingCategories', [
            'categories' => $categories,
            'totalMatches' => KeptStreams::query($user)->count(),
        ]);
    }

    /** The slug the category page route accepts, as resources/js/utils categoryUrl() builds it. */
    private function routeSlug(string $name): string
    {
        $slug = preg_replace('/-+/', '-', preg_replace('/\s+/u', '-', preg_replace('/[^a-z0-9\s-]/', '', str_replace('&', 'and', mb_strtolower($name)))));

        return substr($slug, 0, 100) ?: '-';
    }

    /**
     * Live cards of the given channels, busiest first, cached for a minute.
     *
     * @param  Collection<int, TrackedChannel>  $channels
     * @return array{cards: list<array<string, mixed>>, unavailable: bool}
     */
    private function liveCards(User $user, Collection $channels, TwitchGqlService $twitch): array
    {
        $cards = [];
        $unavailable = false;
        if ($channels->isNotEmpty()) {
            $logins = $channels->pluck('user_login')->map(fn ($l) => strtolower($l))->unique()->sort()->values()->all();
            try {
                $cards = Cache::remember(
                    'following:'.$user->id.':'.sha1(implode(',', $logins)),
                    60,
                    fn () => $twitch->getLiveCardsByUsers($logins),
                );
            } catch (TwitchUnavailable) {
                $unavailable = true;
            }
        }

        usort($cards, fn (array $a, array $b) => ($b['viewer_count'] ?? 0) <=> ($a['viewer_count'] ?? 0));

        return ['cards' => $cards, 'unavailable' => $unavailable];
    }
}
