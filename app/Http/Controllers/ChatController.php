<?php

namespace App\Http\Controllers;

use App\Services\Chat\ChatAssets;
use App\Services\Chat\ChatDemand;
use App\Services\Chat\RecentMessages;
use App\Services\Chat\ReplayChat;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class ChatController extends Controller
{
    public function bootstrap(string $login, Request $request, TwitchGqlService $twitch, ChatAssets $assets, RecentMessages $recent): JsonResponse
    {
        $login = strtolower($login);
        // The person's emote format; the 7TV files differ per format.
        $format = in_array($request->query('format'), ChatAssets::FORMATS, true) ? $request->query('format') : 'webp';

        try {
            $channelId = Cache::get("chat:channel-id:{$login}");
            if ($channelId === null) {
                $channel = $twitch->getChannel($login);
                if ($channel === null) {
                    abort(404);
                }
                $channelId = (string) $channel['id'];
                Cache::put("chat:channel-id:{$login}", $channelId, 3600);
            }

            return response()->json([
                'channel_id' => $channelId,
                'badges' => (object) $assets->badges($channelId),
                'emotes' => (object) $assets->emotes($channelId, $format),
                'recent' => $recent->for($login),
            ]);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }

    public function presence(string $login, ChatDemand $demand): Response
    {
        $demand->touch($login);

        return response()->noContent();
    }

    /** Past chat around an offset (seconds) of a video, for the replay panel. */
    public function replay(string $id, Request $request, ReplayChat $replay): JsonResponse
    {
        $offset = (int) ($request->validate(['offset' => ['nullable', 'integer', 'min:0', 'max:172800']])['offset'] ?? 0);

        try {
            return response()->json(['messages' => $replay->at($id, $offset)]);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
    }
}
