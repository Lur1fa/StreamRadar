<?php

namespace App\Services\Chat;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Which channels have at least one browser watching chat, as login => unix time of last touch. */
class ChatDemand
{
    private const KEY = 'chat:demand';

    public function touch(string $login): void
    {
        $login = strtolower($login);

        try {
            Cache::lock('chat:demand:lock', 5)->block(5, function () use ($login) {
                $all = $this->prune(Cache::get(self::KEY, []), 600);
                $all[$login] = now()->getTimestamp();
                Cache::put(self::KEY, $all, 3600);
            });
        } catch (LockTimeoutException) {
            // A heartbeat repeats every 30 s; one missed under load is harmless.
            Log::debug('Chat presence skipped: demand lock busy', ['login' => $login]);
        }
    }

    /** @return list<string> */
    public function wanted(int $maxAge = 120): array
    {
        return array_map('strval', array_keys($this->prune(Cache::get(self::KEY, []), $maxAge)));
    }

    /** @param array<string, int> $all */
    private function prune(array $all, int $maxAge): array
    {
        $cutoff = now()->getTimestamp() - $maxAge;

        return array_filter($all, fn ($t) => $t >= $cutoff);
    }
}
