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
    private const WINDOW = 30;

    private const TTL = 300;

    public function __construct(private TwitchGqlService $twitch, private ImageRelay $images) {}

    /**
     * About 60 messages around the offset rounded down to 30 s (the same rounded
     * offset is what Twitch is asked for, so the cached window matches its key).
     *
     * @return list<array<string, mixed>>
     *
     * @throws TwitchUnavailable
     */
    public function at(string $videoId, int $offset): array
    {
        $rounded = intdiv(max(0, $offset), self::WINDOW) * self::WINDOW;

        return Cache::remember("chat:replay:{$videoId}:{$rounded}", self::TTL, function () use ($videoId, $rounded) {
            $out = array_map($this->map(...), $this->twitch->videoComments($videoId, $rounded));
            usort($out, fn ($a, $b) => [$a['offset'], $a['id']] <=> [$b['offset'], $b['id']]);

            return $out;
        });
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
                    'url' => $this->images->url("https://static-cdn.jtvnw.net/emoticons/v2/{$f['emote_id']}/default/dark/1.0"),
                ];
            }
            $text .= $f['text'];
            $position += $length;
        }

        return [
            'id' => $c['id'],
            'login' => $c['login'],
            'name' => $c['name'] !== '' ? $c['name'] : $c['login'],
            'color' => ($c['color'] ?? '') !== '' ? $c['color'] : null,
            'badges' => $c['badges'],
            'text' => $text,
            'action' => false,
            'emotes' => $emotes,
            'reply' => null,
            'ts' => 0,
            'offset' => $c['offset'],
        ];
    }
}
