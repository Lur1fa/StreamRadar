<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Support\Facades\Cache;

/**
 * Past chat of a video, in the phase-1 chat `message` event shape plus `offset` (seconds).
 * `ts` is 0: replay messages have no wall-clock time and the client orders by `offset`.
 */
class ReplayChat
{
    private const TTL = 300;

    /** For a window without a later message: in a running recording that one may still come. */
    private const LAST_TTL = 4;

    public function __construct(private TwitchGqlService $twitch, private ImageRelay $images, private ThirdPartyBadges $userBadges, private SevenTvCosmetics $sevenTv) {}

    /**
     * About 60 messages around the exact offset (Twitch's window is centred on it).
     * No rounding: a busy chat needs windows that advance a few seconds at a time.
     *
     * @return list<array<string, mixed>>
     *
     * @throws TwitchUnavailable
     */
    public function at(string $videoId, int $offset): array
    {
        $offset = max(0, $offset);

        $key = "chat:replay:{$videoId}:{$offset}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $comments = $this->twitch->videoComments($videoId, $offset);
        $this->sevenTv->preload(array_column($comments, 'user_id'));
        $out = array_map($this->map(...), $comments);
        usort($out, fn ($a, $b) => [$a['offset'], $a['id']] <=> [$b['offset'], $b['id']]);
        Cache::put($key, $out, $out !== [] && end($out)['offset'] > $offset ? self::TTL : self::LAST_TTL);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function map(array $c): array
    {
        $text = '';
        $emotes = [];
        $position = 0; // in code points
        foreach ($c['fragments'] as $f) {
            $length = mb_strlen($f['text'], 'UTF-8');
            if ($f['emote_id'] !== null && $length > 0) {
                $emotes[] = [
                    'id' => $f['emote_id'],
                    'start' => $position,
                    'end' => $position + $length - 1,
                    ...ChatAssets::twitchEmote($this->images, $f['emote_id']),
                ];
            }
            $text .= $f['text'];
            $position += $length;
        }

        $cosmetics = $this->sevenTv->forUser($c['user_id'] ?? '');

        return [
            'id' => $c['id'],
            'user_id' => $c['user_id'] ?? '',
            'login' => $c['login'],
            'name' => $c['name'] !== '' ? $c['name'] : $c['login'],
            'color' => ($c['color'] ?? '') !== '' ? $c['color'] : null,
            'badges' => $c['badges'],
            'extra_badges' => [...$this->userBadges->for($c['user_id'] ?? ''), ...array_filter([$cosmetics['badge']])],
            'paint' => $cosmetics['paint'],
            'emote_set' => $cosmetics['emote_set'],
            'text' => $text,
            'action' => false,
            'emotes' => $emotes,
            'gifs' => [],
            'source_room_id' => null,
            'reply' => null,
            'ts' => 0,
            'offset' => $c['offset'],
        ];
    }
}
