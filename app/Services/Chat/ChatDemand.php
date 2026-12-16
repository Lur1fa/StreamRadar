<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Cache;

/** Which channels have at least one browser watching chat, as login => unix time of last touch. */
class ChatDemand
{
    private const KEY = 'chat:demand';

    public function touch(string $login): void
    {
        $login = strtolower($login);

        Cache::lock('chat:demand:lock', 5)->block(5, function () use ($login) {
            $all = $this->prune(Cache::get(self::KEY, []), 600);
            $all[$login] = now()->getTimestamp();
            Cache::put(self::KEY, $all, 3600);
        });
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
