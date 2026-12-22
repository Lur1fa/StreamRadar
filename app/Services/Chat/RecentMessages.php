<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Cache;

class RecentMessages
{
    public function __construct(private ChatEventMapper $mapper, private SevenTvCosmetics $sevenTv) {}

    /** @return list<array<string, mixed>> */
    public function for(string $login, int $limit = 100): array
    {
        $login = strtolower($login);

        return Cache::remember("chat:recent:{$login}:{$limit}", 10, fn () => $this->fetch($login, $limit));
    }

    /** @return list<array<string, mixed>> */
    private function fetch(string $login, int $limit): array
    {
        $lines = ThirdPartyApi::get('https://recent-messages.robotty.de/api/v2/recent-messages/'.rawurlencode($login), ['limit' => $limit])['messages'] ?? null;

        $parsed = array_filter(array_map(
            fn ($line) => is_string($line) ? IrcMessage::parse($line) : null,
            is_array($lines) ? $lines : [],
        ));
        $this->sevenTv->preload(array_map(fn (IrcMessage $m) => $m->tags['user-id'] ?? '', array_values($parsed)));

        $events = [];
        foreach ($parsed as $msg) {
            $event = $this->mapper->map($msg);
            if ($event !== null && in_array($event['type'], ['message', 'notice'], true)) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
