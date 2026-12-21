<?php

namespace App\Http\Controllers;

use App\Services\Chat\ChatAssets;
use App\Services\Chat\ChatDemand;
use App\Services\Chat\RecentMessages;
use App\Services\Chat\ReplayChat;
use App\Services\Chat\SevenTvAvatars;
use App\Services\Chat\SevenTvCosmetics;
use App\Services\Relay\ImageRelay;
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
        $format = $this->format($request);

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

    /** Name and avatar of the channels in a Shared Chat, by id. */
    public function rooms(Request $request, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        $request->validate(['ids' => ['required', 'string', 'regex:/^\d{1,20}(,\d{1,20}){0,19}$/']]);
        $ids = array_values(array_unique(explode(',', $request->query('ids'))));

        $rooms = [];
        $missing = [];
        foreach ($ids as $id) {
            $cached = Cache::get("chat:room:{$id}");
            if ($cached === null) {
                $missing[] = $id;
            } else {
                $rooms[$id] = $cached;
            }
        }

        try {
            $found = $missing === [] ? [] : array_column($twitch->getUsersByIds($missing), null, 'id');
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
        foreach ($missing as $id) {
            $user = $found[$id] ?? null;
            // An unknown id is cached as false: null would read as a miss.
            $rooms[$id] = $user === null ? false : [
                'login' => $user['login'],
                'display_name' => $user['display_name'],
                'avatar' => $images->url($user['profile_image_url']),
            ];
            Cache::put("chat:room:{$id}", $rooms[$id], 3600);
        }

        return response()->json((object) array_filter($rooms));
    }

    /** 7TV paint definitions by id. */
    public function paints(Request $request, SevenTvCosmetics $sevenTv): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'string', 'regex:/^[0-9A-Za-z]{1,40}(,[0-9A-Za-z]{1,40}){0,49}$/']])['ids'];

        return response()->json((object) $sevenTv->paints(array_values(array_unique(explode(',', $ids)))));
    }

    /** Emotes of chatters' personal 7TV sets, by set id. */
    public function personalEmotes(Request $request, SevenTvCosmetics $sevenTv, ChatAssets $assets): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'string', 'regex:/^[0-9A-Za-z]{1,40}(,[0-9A-Za-z]{1,40}){0,49}$/']])['ids'];
        $format = $this->format($request);

        return response()->json((object) array_map(
            fn (array $emotes) => (object) $assets->sevenTvEntries($emotes, $format),
            $sevenTv->emoteSets(array_values(array_unique(explode(',', $ids)))),
        ));
    }

    /** The person's emote format; the 7TV files differ per format. */
    private function format(Request $request): string
    {
        return in_array($request->query('format'), ChatAssets::FORMATS, true) ? $request->query('format') : 'webp';
    }

    /** The 7TV profile picture of a Twitch account, for the channel header and the user card. */
    public function avatar(Request $request, SevenTvAvatars $avatars): JsonResponse
    {
        $id = $request->validate(['id' => ['required', 'string', 'regex:/^\d{1,20}$/']])['id'];

        return response()->json(['avatar' => $avatars->for($id)]);
    }

    /** A chatter's account, for the user card. */
    public function user(Request $request, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        $login = strtolower($request->validate(['login' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,25}$/']])['login']);

        try {
            // An unknown user is cached as false: null would read as a miss.
            $user = Cache::remember("chat:user-card:{$login}", 600, fn () => $twitch->userCard($login) ?? false);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }
        abort_if($user === false, 404);

        return response()->json([
            'id' => $user['id'],
            'login' => $user['login'],
            'display_name' => $user['display_name'],
            'avatar' => $images->url($user['profile_image_url']),
            'created_at' => $user['created_at'],
        ]);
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
