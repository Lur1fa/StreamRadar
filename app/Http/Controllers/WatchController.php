<?php

namespace App\Http\Controllers;

use App\Services\Relay\RelaySession;
use App\Services\Relay\VideoRelay;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\Watch\ChannelOffline;
use App\Services\Watch\ClipService;
use App\Services\Watch\LivePlaylistService;
use App\Services\Watch\PlaybackForbidden;
use App\Services\Watch\PlaybackService;
use App\Services\Watch\VideoUnavailable;
use App\Services\Watch\VodExtrasService;
use App\Services\Watch\VodPlaybackService;
use App\Services\Watch\VodPlaylistRenderer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** Live playlists for the player. Chunks go through the /relay/v/ location. */
class WatchController extends Controller
{
    private const PLAYLIST_HEADERS = [
        'Content-Type' => 'application/vnd.apple.mpegurl',
        'Cache-Control' => 'no-store',
    ];

    public function __construct(private RelaySession $relaySession) {}

    public function master(Request $request, string $login, PlaybackService $playback): Response
    {
        $login = strtolower($login);

        return $this->guard(fn () => $this->playlist(
            $request,
            $playback->renderMaster("/watch/live/{$login}", $playback->liveVariants($login)),
        ));
    }

    public function variant(Request $request, string $login, string $variant, LivePlaylistService $live): Response
    {
        $login = strtolower($login);

        return $this->guard(fn () => $this->playlist(
            $request,
            $live->variant($login, $variant, $this->relaySession->token($request)),
        ));
    }

    public function vodMaster(Request $request, string $id, VodPlaybackService $vod, PlaybackService $playback): Response
    {
        return $this->guard(fn () => $this->playlist(
            $request,
            $playback->renderMaster("/watch/video/{$id}", $vod->variants($id)),
        ));
    }

    public function vodVariant(Request $request, string $id, string $variant, VodPlaybackService $vod, VodPlaylistRenderer $renderer, VideoRelay $relay): Response
    {
        return $this->guard(function () use ($request, $id, $variant, $vod, $renderer, $relay) {
            $media = $vod->media($id, $variant);
            $token = $this->relaySession->token($request);
            $expires = $this->vodExpiry($media['playlist']->ended);

            try {
                $body = $renderer->render($media['playlist'], $media['baseUrl'], fn (string $uri) => $relay->chunkUrl($uri, $token, $expires));
            } catch (InvalidArgumentException) {
                throw new TwitchUnavailable('Upstream chunk URL cannot be relayed');
            }

            return $this->compressed($request, $this->playlist($request, $body));
        });
    }

    /** The running recording a live stream can be rewound in (null: none), and for how many seconds the stream runs. */
    public function rewind(string $login, VodPlaybackService $vod): Response
    {
        return $this->guard(function () use ($login, $vod) {
            $recording = $vod->liveRecording(strtolower($login));

            return response()->json([
                'video_id' => $recording['video_id'] ?? null,
                'uptime' => $recording === null ? null : max(0, now()->timestamp - Carbon::parse($recording['started_at'])->timestamp),
            ])->header('Cache-Control', 'no-store');
        });
    }

    /** Chapters, muted parts and seek previews for the player's bar. */
    public function vodExtras(Request $request, string $id, VodExtrasService $extras): Response
    {
        return $this->guard(function () use ($request, $id, $extras) {
            $token = $this->relaySession->token($request);

            return response()->json($extras->extras($id, $token))
                ->header('Cache-Control', 'no-store')
                ->withCookie($this->relaySession->cookie($token));
        });
    }

    public function clip(Request $request, string $slug, ClipService $clips): Response
    {
        return $this->guard(function () use ($request, $slug, $clips) {
            $token = $this->relaySession->token($request);
            $sources = $clips->sources($slug, $token);
            if ($sources === null) {
                throw new VideoUnavailable("Clip {$slug} not found");
            }

            return response()->json($sources)
                ->header('Cache-Control', 'no-store')
                ->withCookie($this->relaySession->cookie($token));
        });
    }

    public function state(string $login, LivePlaylistService $live): JsonResponse
    {
        return response()->json($live->state(strtolower($login)))->header('Cache-Control', 'no-store');
    }

    /**
     * A playlist that still grows is reloaded, and hls.js stops when a known chunk
     * comes back under another URL: its expiry moves in steps of the lifetime.
     */
    private function vodExpiry(bool $ended): int
    {
        $now = (int) now()->timestamp;
        $ttl = (int) config('relay.vod_ttl');

        return $ended ? $now + $ttl : (intdiv($now, $ttl) + 2) * $ttl;
    }

    /** The relay cookie goes with every playlist, so it outlives a long watch. */
    private function playlist(Request $request, string $body): Response
    {
        return response($body, 200, self::PLAYLIST_HEADERS)
            ->withCookie($this->relaySession->cookie($this->relaySession->token($request)));
    }

    /** A long broadcast's playlist is hundreds of KB, reloaded every few seconds while it runs. */
    private function compressed(Request $request, Response $response): Response
    {
        $response->setVary('Accept-Encoding', false);
        if (in_array('gzip', $request->getEncodings(), true)) {
            $response->setContent(gzencode((string) $response->getContent(), 4));
            $response->headers->set('Content-Encoding', 'gzip');
        }

        return $response;
    }

    private function guard(Closure $respond): Response
    {
        try {
            return $respond();
        } catch (ChannelOffline) {
            return response()->json(['error' => 'offline'], 404);
        } catch (VideoUnavailable) {
            return response()->json(['error' => 'unavailable'], 404);
        } catch (PlaybackForbidden $e) {
            return response()->json(['error' => 'forbidden', 'reason' => $e->getMessage()], 403);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }
}
