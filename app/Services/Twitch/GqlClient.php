<?php

namespace App\Services\Twitch;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GqlClient
{
    public const ENDPOINT = 'https://gql.twitch.tv/gql';

    public const DEFAULT_CLIENT_ID = 'kimne78kx3ncx6brgo4mv6wki5h1ko';

    public const DEFAULT_PLAYBACK_HASH = 'ed230aa1e33e07eebb8928504583da78a5173989fadfb1ac94be06a04f3cdbe9';

    private const CIRCUIT_BREAKER_KEY = 'twitch_gql_circuit_open';

    private const CIRCUIT_FAILURE_COUNT_KEY = 'twitch_gql_failure_count';

    private const CIRCUIT_FAILURE_THRESHOLD = 5;

    private const CIRCUIT_OPEN_SECONDS = 60;

    private const CONNECT_TIMEOUT_SECONDS = 3;

    private const REQUEST_TIMEOUT_SECONDS = 15;

    public function clientId(): string
    {
        return $this->settingOr('twitch_gql_client_id', self::DEFAULT_CLIENT_ID);
    }

    public function playbackHash(): string
    {
        return $this->settingOr('twitch_playback_hash', self::DEFAULT_PLAYBACK_HASH);
    }

    /** @return array<string, mixed> the `data` object */
    public function query(string $query, array $variables = [], array $headers = []): array
    {
        return $this->answer($query, $variables, $headers)['data'];
    }

    /**
     * Like query(), with the errors Twitch reported inside a field, for a list where some entries can fail.
     *
     * @return array{data: array<string, mixed>, errors?: list<array{message?: string, path?: list<string|int>}>}
     */
    public function answer(string $query, array $variables = [], array $headers = []): array
    {
        $body = ['query' => $query];
        if ($variables !== []) {
            $body['variables'] = $variables;
        }

        return $this->send($body, $headers);
    }

    /** @return array<string, mixed> the `data` object */
    public function persisted(string $operationName, string $sha256, array $variables, string $fallbackQuery, array $headers = []): array
    {
        $body = [
            'operationName' => $operationName,
            'variables' => (object) $variables,
            'extensions' => ['persistedQuery' => ['version' => 1, 'sha256Hash' => $sha256]],
        ];

        $json = $this->send($body, $headers, allowNotFound: true);

        if ($json === null) {
            $body = ['operationName' => $operationName, 'query' => $fallbackQuery, 'variables' => (object) $variables];
            $json = $this->send($body, $headers);
        }

        return $json['data'];
    }

    private function settingOr(string $key, string $default): string
    {
        $value = Setting::get($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * @return array{data: array}|null null only when $allowNotFound and the persisted query is unknown
     */
    private function send(array $body, array $headers, bool $allowNotFound = false): ?array
    {
        if (Cache::has(self::CIRCUIT_BREAKER_KEY)) {
            throw new GqlCircuitOpen('Twitch GraphQL circuit breaker open, skipping request');
        }

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->withHeaders(array_merge($headers, [
                    'Client-Id' => $this->clientId(),
                    'User-Agent' => config('relay.user_agent'),
                    'Content-Type' => 'application/json',
                ]))
                ->withBody(json_encode($body), 'application/json')
                ->post(self::ENDPOINT)
                ->throw();
        } catch (RequestException|ConnectionException $e) {
            $this->recordFailure();
            throw new TwitchUnavailable('Twitch GraphQL request failed: '.$e->getMessage(), 0, $e);
        }

        $json = $response->json();
        $errors = is_array($json) ? ($json['errors'] ?? []) : [];

        if ($allowNotFound && collect($errors)->contains(fn ($e) => ($e['message'] ?? null) === 'PersistedQueryNotFound')) {
            $this->recordSuccess();

            return null;
        }

        if (collect($errors)->contains(fn ($e) => is_array($e)
            && (($e['extensions']['code'] ?? null) === 'IntegrityCheckFailed' || ($e['message'] ?? null) === 'failed integrity check'))) {
            // Twitch answered, so the transport is healthy: never count it toward the breaker.
            $this->recordSuccess();
            $label = $this->integrityLabel($body);
            $this->warnIntegrity($label);
            throw new TwitchIntegrityRequired("Twitch requires an integrity token for: {$label}");
        }

        if (! is_array($json) || ! isset($json['data']) || ! is_array($json['data'])) {
            $this->recordFailure();
            $message = $errors[0]['message'] ?? 'empty response';
            throw new TwitchUnavailable('Twitch GraphQL error: '.$message);
        }

        $this->recordSuccess();

        // Twitch answers null without an error for something that does not exist. Null with an
        // error means it could not look, which callers must not read as "not found".
        foreach ($errors as $error) {
            $field = $error['path'][0] ?? null;
            if (is_string($field) && ! isset($json['data'][$field])) {
                throw new TwitchUnavailable("Twitch GraphQL error for {$field}: ".($error['message'] ?? 'unknown'));
            }
        }

        return $json;
    }

    /** The first field of the query's selection, e.g. `games` or `searchFor`. */
    private function integrityLabel(array $body): string
    {
        if (is_string($body['query'] ?? null) && preg_match('/\{\s*(\w+)/', $body['query'], $m)) {
            return $m[1];
        }

        return is_string($body['operationName'] ?? null) ? $body['operationName'] : 'unknown';
    }

    /** Logged at most once an hour so operators can see it without flooding the log. */
    private function warnIntegrity(string $label): void
    {
        try {
            if (Cache::add('twitch:integrity-warned', true, 3600)) {
                Log::warning("Twitch now requires an integrity token for: {$label}");
            }
        } catch (\Throwable) {
            // A failing cache or log must never turn a refusal into a different error.
        }
    }

    private function recordSuccess(): void
    {
        Cache::forget(self::CIRCUIT_FAILURE_COUNT_KEY);
    }

    private function recordFailure(): void
    {
        $count = (int) Cache::get(self::CIRCUIT_FAILURE_COUNT_KEY, 0) + 1;
        Cache::put(self::CIRCUIT_FAILURE_COUNT_KEY, $count, self::CIRCUIT_OPEN_SECONDS);

        if ($count >= self::CIRCUIT_FAILURE_THRESHOLD) {
            Cache::put(self::CIRCUIT_BREAKER_KEY, true, self::CIRCUIT_OPEN_SECONDS);
            Cache::forget(self::CIRCUIT_FAILURE_COUNT_KEY);
            Log::warning('Twitch GraphQL circuit breaker opened after '.self::CIRCUIT_FAILURE_THRESHOLD.' consecutive failures, blocking requests for '.self::CIRCUIT_OPEN_SECONDS.'s');
        }
    }
}
