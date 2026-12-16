<?php

namespace App\Http\Controllers;

use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class VideoController extends Controller
{
    public function show(Request $request, string $id, TwitchGqlService $twitch, ImageRelay $images): Response
    {
        $twitchUrl = 'https://www.twitch.tv/videos/'.$id;
        $startAt = $this->startAt($request);

        try {
            // Shared by all accounts, so cached raw; images are relayed after the cache.
            $video = Cache::remember('video:'.$id, 60, fn () => $twitch->video($id));
        } catch (TwitchUnavailable) {
            return Inertia::render('Video', [
                'video' => null,
                'startAt' => $startAt,
                'twitchUrl' => $twitchUrl,
                'unavailable' => true,
            ]);
        }

        abort_if($video === null, 404);

        $video['thumbnail_url'] = $images->url($video['thumbnail_url']);
        $video['owner']['profile_image_url'] = $images->url($video['owner']['profile_image_url']);

        return Inertia::render('Video', [
            'video' => $video,
            'startAt' => min($startAt, $video['length_seconds']),
            'twitchUrl' => $twitchUrl,
            'unavailable' => false,
        ]);
    }

    /** `?t=` in whole seconds; anything else is 0. The upper bound is applied once the length is known. */
    private function startAt(Request $request): int
    {
        $t = $request->query('t');

        return is_string($t) && preg_match('/^[0-9]{1,9}$/', $t) === 1 ? (int) $t : 0;
    }
}
