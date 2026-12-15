<?php

namespace App\Services\Twitch;

use App\Support\Twitch;

class TwitchGqlService
{
    /** Logins or ids per users query. */
    private const BATCH_SIZE = 100;

    /** Category aliases per query. */
    private const CATEGORY_BATCH_SIZE = 50;

    public function __construct(private GqlClient $gql) {}

    /** @return array{success: bool, message: string} */
    public function testConnection(): array
    {
        try {
            $this->gql->query('query { user(login: "twitch") { id } }');

            return ['success' => true, 'message' => 'Connection successful'];
        } catch (TwitchUnavailable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /** @return array<int, array{id: string, name: string, box_art_url: ?string}> */
    public function searchCategories(string $query, int $limit = 20): array
    {
        $data = $this->gql->query(GqlQueries::SEARCH_CATEGORIES, ['query' => $query, 'first' => $limit]);

        $out = [];
        foreach ($data['searchCategories']['edges'] ?? [] as $edge) {
            if (! empty($edge['node'])) {
                $out[] = $this->category($edge['node']);
            }
        }

        return $out;
    }

    /** @return array<int, array{id: string, name: string, box_art_url: ?string}> in input order */
    public function getCategories(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values($ids), self::CATEGORY_BATCH_SIZE) as $chunk) {
            $variables = [];
            foreach ($chunk as $i => $id) {
                $variables["id{$i}"] = (string) $id;
            }
            $data = $this->gql->query(GqlQueries::categoriesById(count($chunk)), $variables);
            foreach (array_keys($chunk) as $i) {
                if (! empty($data["c{$i}"])) {
                    $out[] = $this->category($data["c{$i}"]);
                }
            }
        }

        return $out;
    }

    /**
     * Streams of a category, most viewed first, following cursors.
     *
     * @return array<int, array<string, mixed>> Helix-shaped streams
     */
    public function getAllStreamsForCategory(string $gameId, int $maxPages = 5): array
    {
        $all = [];
        $after = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $variables = ['id' => $gameId, 'first' => 100];
            if ($after !== null) {
                $variables['after'] = $after;
            }
            $streams = $this->gql->query(GqlQueries::CATEGORY_STREAMS, $variables)['game']['streams'] ?? null;
            $edges = $streams['edges'] ?? [];

            if (empty($edges)) {
                break;
            }

            foreach ($edges as $edge) {
                $all[] = StreamMapper::toHelix($edge['node']);
            }

            $after = end($edges)['cursor'] ?? null;
            if (! ($streams['pageInfo']['hasNextPage'] ?? false) || $after === null) {
                break;
            }
        }

        return $all;
    }

    /** @return array<int, array<string, mixed>> Helix-shaped streams of the live channels */
    public function getStreamsByUsers(array $logins): array
    {
        $all = [];
        foreach ($this->users(GqlQueries::USERS_BY_LOGIN, 'logins', $logins) as $user) {
            if (! empty($user['stream'])) {
                $all[] = StreamMapper::toHelix($user['stream']);
            }
        }

        return $all;
    }

    /** @return array<int, array{id: string, login: string, display_name: string, profile_image_url: ?string}> */
    public function getUsers(array $logins): array
    {
        return array_map($this->user(...), $this->users(GqlQueries::USERS_BY_LOGIN, 'logins', $logins));
    }

    /** @return array<int, array{id: string, login: string, display_name: string, profile_image_url: ?string}> */
    public function getUsersByIds(array $ids): array
    {
        return array_map($this->user(...), $this->users(GqlQueries::USERS_BY_ID, 'ids', $ids));
    }

    /** @return array{value: string, signature: string} */
    public function streamPlaybackToken(string $login, string $deviceId): array
    {
        $data = $this->gql->persisted(
            'PlaybackAccessToken',
            $this->gql->playbackHash(),
            ['isLive' => true, 'login' => $login, 'isVod' => false, 'vodID' => '', 'playerType' => 'site', 'platform' => 'web'],
            GqlQueries::PLAYBACK_TOKEN,
            ['X-Device-Id' => $deviceId],
        );

        $token = $data['streamPlaybackAccessToken'] ?? null;
        if (! is_array($token) || empty($token['value']) || empty($token['signature'])) {
            throw new TwitchUnavailable('Twitch returned no playback token');
        }

        return ['value' => $token['value'], 'signature' => $token['signature']];
    }

    /** @return array<int, array<string, mixed>> raw user nodes, BATCH_SIZE per request */
    private function users(string $query, string $variable, array $values): array
    {
        $all = [];
        foreach (array_chunk(array_values($values), self::BATCH_SIZE) as $chunk) {
            foreach ($this->gql->query($query, [$variable => $chunk])['users'] ?? [] as $user) {
                if (! empty($user)) {
                    $all[] = $user;
                }
            }
        }

        return $all;
    }

    private function user(array $u): array
    {
        return [
            'id' => (string) $u['id'],
            'login' => $u['login'],
            'display_name' => $u['displayName'] ?? $u['login'],
            'profile_image_url' => $u['profileImageURL'] ?? null,
        ];
    }

    private function category(array $n): array
    {
        return [
            'id' => (string) $n['id'],
            'name' => $n['name'],
            'box_art_url' => Twitch::templateFromSized($n['boxArtURL'] ?? null),
        ];
    }
}
