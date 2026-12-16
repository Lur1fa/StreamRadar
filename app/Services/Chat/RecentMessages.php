<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class RecentMessages
{
    public function __construct(private ChatEventMapper $mapper) {}

    /** @return list<array<string, mixed>> */
    public function for(string $login, int $limit = 100): array
    {
        $login = strtolower($login);

        return Cache::remember("chat:recent:{$login}:{$limit}", 10, fn () => $this->fetch($login, $limit));
    }

    /** @return list<array<string, mixed>> */
    private function fetch(string $login, int $limit): array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => config('relay.user_agent')])
                ->withoutRedirecting()
                ->timeout(5)
                ->get('https://recent-messages.robotty.de/api/v2/recent-messages/'.rawurlencode($login), ['limit' => $limit]);
            if (! $response->successful()) {
                return [];
            }
            $lines = $response->json('messages');
        } catch (Throwable) {
            return [];
        }

        $events = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $msg = is_string($line) ? IrcMessage::parse($line) : null;
            $event = $msg === null ? null : $this->mapper->map($msg);
            if ($event !== null && in_array($event['type'], ['message', 'notice'], true)) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
