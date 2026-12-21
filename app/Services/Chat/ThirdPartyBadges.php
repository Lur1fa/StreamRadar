<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * FrankerFaceZ and Chatterino badges, which those services list per Twitch user id.
 * Each list is cached on its own (1 h, or 5 min as empty when it failed) and kept in
 * the process as well, because the chat relay is one long-lived worker.
 */
class ThirdPartyBadges
{
    private const TTL = 3600;

    private const FAILED_TTL = 300;

    /** @var array<string, array{expires: int, list: array{badges: array<array-key, array<string, string>>, users: array<array-key, list<int|string>>}}> */
    private array $memory = [];

    public function __construct(private ImageRelay $images) {}

    /** @return list<array{key: string, title: string, url: string, color?: string}> */
    public function for(string $userId): array
    {
        if ($userId === '') {
            return [];
        }

        $out = [];
        foreach (['ffz' => $this->ffz(...), 'chatterino' => $this->chatterino(...)] as $name => $fetch) {
            $list = $this->list($name, $fetch);
            foreach ($list['users'][$userId] ?? [] as $badge) {
                $out[] = $list['badges'][$badge];
            }
        }

        return $out;
    }

    /** @return array{badges: array<array-key, array<string, string>>, users: array<array-key, list<int|string>>} */
    private function list(string $name, callable $fetch): array
    {
        $now = now()->getTimestamp();
        $kept = $this->memory[$name] ?? null;
        if ($kept !== null && $kept['expires'] > $now) {
            return $kept['list'];
        }

        $cached = Cache::get("chat:user-badges:{$name}");
        if (! is_array($cached) || $cached['expires'] <= $now) {
            $list = $fetch();
            $ttl = $list === null ? self::FAILED_TTL : self::TTL;
            $cached = ['expires' => $now + $ttl, 'list' => $list ?? ['badges' => [], 'users' => []]];
            Cache::put("chat:user-badges:{$name}", $cached, $ttl);
        }
        $this->memory[$name] = $cached;

        return $cached['list'];
    }

    /** @return ?array<mixed> null on any failure */
    private function get(string $url): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => config('relay.user_agent')])
                ->withoutRedirecting()
                ->timeout(5)
                ->get($url);

            return $response->successful() && is_array($response->json('badges')) ? $response->json() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function ffz(): ?array
    {
        $data = $this->get('https://api.frankerfacez.com/v1/badges/ids');
        if ($data === null) {
            return null;
        }

        $badges = [];
        $users = [];
        foreach ($data['badges'] as $b) {
            $id = $b['id'] ?? null;
            $badge = is_int($id) ? $this->badge("ffz:{$id}", $b['title'] ?? null, $b['urls']['2'] ?? null) : null;
            if ($badge === null) {
                continue;
            }
            // FFZ images are white shapes, meant to sit on the badge's own color.
            if (is_string($b['color'] ?? null) && preg_match('/^#[0-9a-f]{6}$/i', $b['color'])) {
                $badge['color'] = $b['color'];
            }
            $badges[$id] = $badge;
            $this->assign($users, $data['users'][$id] ?? null, $id);
        }

        return ['badges' => $badges, 'users' => $users];
    }

    private function chatterino(): ?array
    {
        $data = $this->get('https://api.chatterino.com/badges');
        if ($data === null) {
            return null;
        }

        $badges = [];
        $users = [];
        foreach (array_values($data['badges']) as $i => $b) {
            $badge = $this->badge("chatterino:{$i}", $b['tooltip'] ?? null, $b['image2'] ?? null);
            if ($badge !== null) {
                $badges[$i] = $badge;
                $this->assign($users, $b['users'] ?? null, $i);
            }
        }

        return ['badges' => $badges, 'users' => $users];
    }

    /** @return ?array{key: string, title: string, url: string} */
    private function badge(string $key, mixed $title, mixed $url): ?array
    {
        $relayed = is_string($url) ? $this->images->url($url) : null;

        return $relayed === null ? null : ['key' => $key, 'title' => is_string($title) ? $title : '', 'url' => $relayed];
    }

    /** @param array<array-key, list<int|string>> $users */
    private function assign(array &$users, mixed $ids, int $badge): void
    {
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_int($id) || is_string($id)) {
                $users[$id][] = $badge;
            }
        }
    }
}
