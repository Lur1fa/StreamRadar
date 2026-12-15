<?php

namespace App\Http\Controllers;

use App\Services\Relay\RelaySession;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\Watch\ChannelOffline;
use App\Services\Watch\LivePlaylistService;
use App\Services\Watch\PlaybackForbidden;
use App\Services\Watch\PlaybackService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            $playback->renderMaster($login, $playback->liveVariants($login)),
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

    public function state(string $login, LivePlaylistService $live): JsonResponse
    {
        return response()->json($live->state(strtolower($login)))->header('Cache-Control', 'no-store');
    }

    /** The relay cookie goes with every playlist, so it outlives a long watch. */
    private function playlist(Request $request, string $body): Response
    {
        return response($body, 200, self::PLAYLIST_HEADERS)
            ->withCookie($this->relaySession->cookie($this->relaySession->token($request)));
    }

    private function guard(Closure $respond): Response
    {
        try {
            return $respond();
        } catch (ChannelOffline) {
            return response()->json(['error' => 'offline'], 404);
        } catch (PlaybackForbidden $e) {
            return response()->json(['error' => 'forbidden', 'reason' => $e->getMessage()], 403);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }
}
