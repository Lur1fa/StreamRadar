<?php

namespace App\Http\Controllers;

use App\Models\TrackedChannel;
use App\Models\WatchPosition;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Twitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class VideoController extends Controller
{
    public function show(Request $request, string $id, TwitchGqlService $twitch, ImageRelay $images): Response
    {
        $twitchUrl = Twitch::videoUrl($id);
        $startAt = $this->startAt($request);

        try {
            $video = $this->video($id, $twitch);
        } catch (TwitchUnavailable) {
            return Inertia::render('Video', [
                'video' => null,
                'startAt' => $startAt,
                'resumeAt' => null,
                'twitchUrl' => $twitchUrl,
                'unavailable' => true,
            ]);
        }

        if ($video === null) {
            // Deleted on Twitch, so nobody can go on watching it.
            WatchPosition::where('video_id', $id)->delete();
            abort(404);
        }

        $position = WatchPosition::ownedBy($request->user())->where('video_id', $id)->first();
        // The copies of a running broadcast go stale (its picture, a changed title).
        if ($position) {
            $position->timestamps = false;
            $position->fill(WatchPosition::videoColumns($video))->save();
        }

        $video['thumbnail_url'] = $images->url($video['thumbnail_url']);
        $video['owner']['profile_image_url'] = $images->url($video['owner']['profile_image_url']);

        return Inertia::render('Video', [
            'video' => $video,
            'startAt' => $startAt === null ? null : min($startAt, $video['length_seconds']),
            'resumeAt' => $startAt === null ? $position?->position : null,
            'tracked' => TrackedChannel::follows($request->user(), $video['owner']['login']),
            'twitchUrl' => $twitchUrl,
            'unavailable' => false,
        ]);
    }

    /** Body: `{position, length}` in seconds. Near the end the video counts as watched and its position goes. */
    public function savePosition(Request $request, string $id, TwitchGqlService $twitch): HttpResponse
    {
        $data = $request->validate([
            'position' => ['required', 'integer', 'min:0', 'max:999999999'],
            'length' => ['required', 'integer', 'min:1', 'max:999999999'],
        ]);
        $length = (int) $data['length'];
        $position = min((int) $data['position'], $length);
        if ($position < WatchPosition::MIN_SECONDS) {
            return response()->noContent();
        }

        $user = $request->user();
        $saved = WatchPosition::ownedBy($user)->where('video_id', $id)->first();
        $nearEnd = WatchPosition::nearEnd($position, $length);
        if ($saved && ! $nearEnd) {
            $saved->fill(['position' => $position, 'length' => $length])->touch();

            return response()->noContent();
        }

        try {
            $video = $this->video($id, $twitch);
        } catch (TwitchUnavailable) {
            return response()->noContent(503);
        }
        abort_if($video === null, 404);

        if ($nearEnd && ! $video['recording']) {
            $saved?->delete();
        } else {
            WatchPosition::updateOrCreateFor($user, ['video_id' => $id], ['position' => $position, 'length' => $length, ...WatchPosition::videoColumns($video)]);
        }

        return response()->noContent();
    }

    public function forgetPosition(Request $request, string $id): RedirectResponse
    {
        WatchPosition::ownedBy($request->user())->where('video_id', $id)->delete();

        return back();
    }

    /**
     * Shared by all accounts, so cached raw; images are relayed after the cache.
     *
     * @return ?array<string, mixed>
     */
    private function video(string $id, TwitchGqlService $twitch): ?array
    {
        // A video that does not exist is cached as false: null would read as a miss.
        return Cache::remember('video:'.$id, 60, fn () => $twitch->video($id) ?? false) ?: null;
    }

    /** `?t=` as seconds or like Twitch's `1h2m3s`; null for anything else. The upper bound is applied once the length is known. */
    private function startAt(Request $request): ?int
    {
        $t = $request->query('t');
        if (! is_string($t) || preg_match('/^(?=\d)(?:(\d{1,4})h)?(?:(\d{1,6})m)?(?:(\d{1,9})s?)?$/D', $t, $m) !== 1) {
            return null;
        }

        return (int) ($m[1] ?? 0) * 3600 + (int) ($m[2] ?? 0) * 60 + (int) ($m[3] ?? 0);
    }
}
