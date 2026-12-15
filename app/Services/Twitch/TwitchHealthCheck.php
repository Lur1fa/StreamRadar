<?php

namespace App\Services\Twitch;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Live, end-to-end check of the Twitch connection, used by the Settings test
 * button and `php artisan twitch:check`. Details are short fixed texts: raw
 * errors can contain URLs or tokens and only go to the log.
 */
class TwitchHealthCheck
{
    public function __construct(private GqlClient $gql, private TwitchGqlService $twitch) {}

    /** @return list<array{check: string, ok: bool, detail: string}> */
    public function run(): array
    {
        return [
            $this->check('graphql', 'Twitch did not answer', function () {
                $this->gql->query('query { user(login: "twitch") { id } }');
            }),
            $this->check('playback_token', 'Token request failed', function () {
                $this->twitch->streamPlaybackToken('twitch', bin2hex(random_bytes(16)));
            }),
        ];
    }

    /** @return array{check: string, ok: bool, detail: string} */
    protected function check(string $name, string $failure, callable $probe): array
    {
        try {
            $probe();

            return ['check' => $name, 'ok' => true, 'detail' => 'OK'];
        } catch (TwitchUnavailable $e) {
            return ['check' => $name, 'ok' => false, 'detail' => $failure];
        } catch (Throwable $e) {
            Log::info('Twitch check failed', ['check' => $name, 'exception' => $e::class]);

            return ['check' => $name, 'ok' => false, 'detail' => $failure];
        }
    }
}
