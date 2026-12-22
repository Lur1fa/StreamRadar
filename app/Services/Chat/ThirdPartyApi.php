<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Http;
use Throwable;

/** The emote, badge and chat history services besides Twitch: the chat works without them, so a failure is null. */
class ThirdPartyApi
{
    /** @return ?array<mixed> */
    public static function get(string $url, array $query = []): ?array
    {
        return self::send('get', $url, $query);
    }

    /** @return ?array<mixed> */
    public static function post(string $url, array $data): ?array
    {
        return self::send('post', $url, $data);
    }

    private static function send(string $method, string $url, array $data): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => config('relay.user_agent')])
                ->withoutRedirecting()
                ->timeout(5)
                ->{$method}($url, $data);

            return $response->successful() && is_array($response->json()) ? $response->json() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
