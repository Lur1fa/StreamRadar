<?php

namespace App\Http\Controllers;

use App\Models\TrackedChannel;
use App\Services\Browse\StreamCardData;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class FollowingController extends Controller
{
    public function index(Request $request, TwitchGqlService $twitch, ImageRelay $images): Response
    {
        $channels = TrackedChannel::ownedBy($request->user())->where('is_active', true)->get();

        $cards = [];
        $unavailable = false;
        if ($channels->isNotEmpty()) {
            $logins = $channels->pluck('user_login')->map(fn ($l) => strtolower($l))->unique()->sort()->values()->all();
            try {
                $cards = Cache::remember(
                    'following:'.$request->user()->id.':'.sha1(implode(',', $logins)),
                    60,
                    fn () => $twitch->getLiveCardsByUsers($logins),
                );
            } catch (TwitchUnavailable) {
                $unavailable = true;
            }
        }

        usort($cards, fn (array $a, array $b) => ($b['viewer_count'] ?? 0) <=> ($a['viewer_count'] ?? 0));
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
            'live' => array_map(StreamCardData::from(...), $cards),
            'offline' => $offline,
            'unavailable' => $unavailable,
        ]);
    }
}
