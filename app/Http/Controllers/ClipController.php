<?php

namespace App\Http\Controllers;

use App\Models\TrackedChannel;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\Watch\ClipService;
use App\Support\Twitch;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClipController extends Controller
{
    public function show(Request $request, string $slug, ClipService $clips, ImageRelay $images): Response
    {
        $twitchUrl = Twitch::clipUrl($slug);

        try {
            // Same 60 s cache as /watch/clip, so the page and its sources ask Twitch once.
            $clip = $clips->clip($slug);
        } catch (TwitchUnavailable) {
            return Inertia::render('Clip', ['clip' => null, 'twitchUrl' => $twitchUrl, 'unavailable' => true]);
        }

        abort_if($clip === null, 404);

        // Metadata only: the playback token and Twitch source URLs never reach the page.
        $clip = collect($clip)->except(['token', 'qualities'])->all();
        $clip['thumbnail_url'] = $images->url($clip['thumbnail_url']);
        $clip['broadcaster']['profile_image_url'] = $images->url($clip['broadcaster']['profile_image_url'] ?? null);

        return Inertia::render('Clip', [
            'clip' => $clip,
            'tracked' => TrackedChannel::follows($request->user(), $clip['broadcaster']['login']),
            'twitchUrl' => $twitchUrl,
            'unavailable' => false,
        ]);
    }
}
