<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;

final class ChatEventMapper
{
    public function __construct(private ImageRelay $images, private ThirdPartyBadges $userBadges) {}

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
                'message' => ($m->trailing !== null && $m->trailing !== '') ? $this->message($m) : null,
            ],
            'CLEARMSG' => $channel === null ? null : [
                'type' => 'delete', 'channel' => $channel, 'id' => $m->tags['target-msg-id'] ?? '',
            ],
            'CLEARCHAT' => $channel === null ? null : (
                ($m->trailing !== null && $m->trailing !== '')
                    ? ['type' => 'clear_user', 'channel' => $channel, 'login' => $m->trailing]
                    : ['type' => 'clear_all', 'channel' => $channel]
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

        return [
            'id' => $m->tags['id'] ?? '',
            'user_id' => $m->tags['user-id'] ?? '',
            'login' => $login,
            'name' => $name,
            'color' => ($m->tags['color'] ?? '') !== '' ? $m->tags['color'] : null,
            'badges' => $this->badges($m->tags['badges'] ?? ''),
            'extra_badges' => $this->userBadges->for($m->tags['user-id'] ?? ''),
            'text' => $text,
            'action' => $action,
            'emotes' => $this->emotes($m->tags['emotes'] ?? ''),
            'reply' => $replyLogin !== '' ? ['login' => $replyLogin, 'text' => $m->tags['reply-parent-msg-body'] ?? ''] : null,
            'ts' => (int) ($m->tags['tmi-sent-ts'] ?? 0),
        ];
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

    /** @return list<array{id: string, start: int, end: int, url: ?string}> */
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
                    'url' => $this->images->url("https://static-cdn.jtvnw.net/emoticons/v2/{$id}/default/dark/1.0"),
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
