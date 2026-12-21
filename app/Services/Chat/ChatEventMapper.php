<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;

final class ChatEventMapper
{
    public function __construct(private ImageRelay $images, private ThirdPartyBadges $userBadges, private SevenTvCosmetics $sevenTv) {}

    /** @return array<string, mixed>|null */
    public function map(IrcMessage $m): ?array
    {
        $channel = $this->channel($m);

        return match ($m->command) {
            'PRIVMSG' => $channel === null ? null : ['type' => 'message', 'channel' => $channel] + $this->message($m),
            'USERNOTICE' => $channel === null ? null : [
                'type' => 'notice',
                'channel' => $channel,
                'id' => $m->tags['id'] ?? '',
                'text' => $m->tags['system-msg'] ?? '',
                'source_room_id' => $this->sourceRoom($m),
                'message' => ($m->trailing !== null && $m->trailing !== '') ? $this->message($m) : null,
            ],
            'CLEARMSG' => $channel === null ? null : [
                'type' => 'delete',
                'channel' => $channel,
                'id' => $m->tags['target-msg-id'] ?? '',
                'login' => strtolower($m->tags['login'] ?? ''),
                'text' => $m->trailing ?? '',
                'ts' => (int) ($m->tags['tmi-sent-ts'] ?? 0),
            ],
            'CLEARCHAT' => $channel === null ? null : (
                ($m->trailing !== null && $m->trailing !== '')
                    ? [
                        'type' => 'clear_user',
                        'channel' => $channel,
                        'login' => $m->trailing,
                        // Seconds of a timeout; none for a ban.
                        'duration' => isset($m->tags['ban-duration']) ? (int) $m->tags['ban-duration'] : null,
                        'ts' => (int) ($m->tags['tmi-sent-ts'] ?? 0),
                    ]
                    : ['type' => 'clear_all', 'channel' => $channel, 'ts' => (int) ($m->tags['tmi-sent-ts'] ?? 0)]
            ),
            'ROOMSTATE' => $channel === null ? null : $this->roomState($m, $channel),
            default => null,
        };
    }

    private function channel(IrcMessage $m): ?string
    {
        $c = $m->params[0] ?? null;

        return $c === null ? null : ltrim($c, '#');
    }

    /** @return array<string, mixed> */
    private function message(IrcMessage $m): array
    {
        $text = $m->trailing ?? '';
        $action = false;
        if (preg_match('/^\x01ACTION ?(.*?)\x01?$/s', $text, $a)) {
            $action = true;
            $text = $a[1];
        }

        $login = $m->login() ?? strtolower($m->tags['login'] ?? '');
        $name = ($m->tags['display-name'] ?? '') !== '' ? $m->tags['display-name'] : $login;
        $replyLogin = $m->tags['reply-parent-user-login'] ?? '';

        $userId = $m->tags['user-id'] ?? '';
        $cosmetics = $this->sevenTv->forUser($userId);

        return [
            'id' => $m->tags['id'] ?? '',
            'user_id' => $userId,
            'login' => $login,
            'name' => $name,
            'color' => ($m->tags['color'] ?? '') !== '' ? $m->tags['color'] : null,
            'badges' => $this->badges($m->tags['badges'] ?? ''),
            'extra_badges' => [...$this->userBadges->for($userId), ...array_filter([$cosmetics['badge']])],
            'paint' => $cosmetics['paint'],
            'emote_set' => $cosmetics['emote_set'],
            'text' => $text,
            'action' => $action,
            'emotes' => $this->emotes($m->tags['emotes'] ?? ''),
            'gifs' => $this->gifs($m->tags['gifs'] ?? ''),
            'source_room_id' => $this->sourceRoom($m),
            'reply' => $replyLogin !== '' ? ['login' => $replyLogin, 'text' => $m->tags['reply-parent-msg-body'] ?? ''] : null,
            'ts' => (int) ($m->tags['tmi-sent-ts'] ?? 0),
        ];
    }

    /** The channel a Shared Chat message was written in, when that is not this one. */
    private function sourceRoom(IrcMessage $m): ?string
    {
        $source = $m->tags['source-room-id'] ?? '';

        return $source === '' || $source === ($m->tags['room-id'] ?? '') ? null : $source;
    }

    /**
     * `start-end|id|url`. The tag's own URL carries a tracking query and a full-size file, so the
     * image is asked for by its GIPHY id instead, 200 px high.
     *
     * @return list<array{id: string, start: int, end: int, url: ?string}>
     */
    private function gifs(string $raw): array
    {
        preg_match_all('#(?<![^,/])(\d{1,4})-(\d{1,4})\|([A-Za-z0-9]{1,64})\|https://[a-z0-9]+\.giphy\.com/#', $raw, $found, PREG_SET_ORDER);

        return array_map(fn (array $g) => [
            'id' => $g[3],
            'start' => (int) $g[1],
            'end' => (int) $g[2],
            'url' => $this->images->url("https://media.giphy.com/media/{$g[3]}/200.webp"),
        ], array_slice($found, 0, 10));
    }

    /** @return list<array{set: string, version: string}> */
    private function badges(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $b) {
            if ($b === '' || ! str_contains($b, '/')) {
                continue;
            }
            [$set, $version] = explode('/', $b, 2);
            $out[] = ['set' => $set, 'version' => $version];
        }

        return $out;
    }

    /** @return list<array{id: string, start: int, end: int, url: ?string, url2: ?string}> */
    private function emotes(string $raw): array
    {
        $out = [];
        foreach (explode('/', $raw) as $group) {
            if (! str_contains($group, ':')) {
                continue;
            }
            [$id, $ranges] = explode(':', $group, 2);
            foreach (explode(',', $ranges) as $range) {
                if (! preg_match('/^(\d+)-(\d+)$/', $range, $r)) {
                    continue;
                }
                $out[] = [
                    'id' => $id,
                    'start' => (int) $r[1],
                    'end' => (int) $r[2],
                    ...ChatAssets::twitchEmote($this->images, $id),
                ];
            }
        }
        usort($out, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $out;
    }

    /** @return array<string, mixed> */
    private function roomState(IrcMessage $m, string $channel): array
    {
        $event = ['type' => 'room_state', 'channel' => $channel];
        $map = [
            'slow' => ['slow', 'int'],
            'subs-only' => ['subs_only', 'bool'],
            'emote-only' => ['emote_only', 'bool'],
            'followers-only' => ['followers_only', 'int'],
            'r9k' => ['r9k', 'bool'],
        ];
        foreach ($map as $tag => [$key, $cast]) {
            if (isset($m->tags[$tag])) {
                $event[$key] = $cast === 'int' ? (int) $m->tags[$tag] : $m->tags[$tag] === '1';
            }
        }

        return $event;
    }
}
