<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Profile pictures people set on 7TV (often animated), by Twitch user id. */
class SevenTvAvatars
{
    private const TTL = 3600;

    private const FAILED_TTL = 300;

    private const QUERY = 'query($id: String!) { users { userByConnection(platform: TWITCH, platformId: $id) { style { activeProfilePicture { images { url mime scale frameCount } } } } } }';

    public function __construct(private ImageRelay $images) {}

    /** Relayed URL, or null when the user has none (or 7TV did not answer). */
    public function for(string $twitchUserId): ?string
    {
        $key = "7tv:avatar:{$twitchUserId}";
        $cached = Cache::get($key);
        if ($cached === null) {
            $images = $this->fetch($twitchUserId);
            // No avatar is cached as an empty string: null would read as a miss.
            $cached = $images === null ? '' : ($this->images->url($this->best($images)) ?? '');
            Cache::put($key, $cached, $images === null ? self::FAILED_TTL : self::TTL);
        }

        return $cached === '' ? null : $cached;
    }

    /** @return ?list<mixed> null on any failure */
    private function fetch(string $twitchUserId): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => config('relay.user_agent')])
                ->withoutRedirecting()
                ->timeout(5)
                ->post('https://api.7tv.app/v4/gql', ['query' => self::QUERY, 'variables' => ['id' => $twitchUserId]]);
            if (! $response->successful() || ! is_array($response->json('data.users'))) {
                return null;
            }
            $images = $response->json('data.users.userByConnection.style.activeProfilePicture.images');

            return is_array($images) ? array_values($images) : [];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The largest WEBP, animated when there is one.
     *
     * @param  list<mixed>  $images
     */
    private function best(array $images): ?string
    {
        $webp = array_filter($images, fn ($i) => is_array($i) && ($i['mime'] ?? null) === 'image/webp' && is_string($i['url'] ?? null));
        usort($webp, fn ($a, $b) => [($b['frameCount'] ?? 1) > 1, $b['scale'] ?? 0] <=> [($a['frameCount'] ?? 1) > 1, $a['scale'] ?? 0]);

        return $webp[0]['url'] ?? null;
    }
}
