<?php

namespace App\Services\Twitch;

use App\Services\Chat\ChatProbe;
use App\Services\Watch\MediaPlaylist;
use App\Services\Watch\PlaybackService;
use App\Support\Redactor;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Live, end-to-end check of the Twitch connection, used by the Settings test
 * button and `php artisan twitch:check`. Details are short fixed texts: raw
 * errors can contain URLs or tokens and only go to the log.
 */
class TwitchHealthCheck
{
    private const PROBE_CATEGORY = '509658'; // Just Chatting: always has live channels

    public function __construct(private GqlClient $gql, private TwitchGqlService $twitch, private PlaybackService $playback, private ChatProbe $chat) {}

    private ?string $login = null;

    /** @return list<array{check: string, ok: bool, detail: string}> */
    public function run(): array
    {
        $chunk = null;
        $this->login = null;

        return [
            $this->check('graphql', 'Twitch did not answer', function () {
                $this->gql->query('query { user(login: "twitch") { id } }');
            }),
            $this->check('playback_token', 'Token request failed', function () {
                $this->twitch->streamPlaybackToken('twitch', bin2hex(random_bytes(16)));
            }),
            $this->check('playlist', 'Live playlist request failed', function () use (&$chunk) {
                $chunk = $this->firstLiveChunk();
            }),
            $this->check('chunk', 'Video chunk request failed', function () use (&$chunk) {
                if ($chunk === null) {
                    throw new RuntimeException('No chunk to fetch');
                }
                $this->playback->get($chunk)->throw();
            }),
            $this->check('chat', 'Chat connection failed', function () {
                if ($this->login === null) {
                    throw new RuntimeException('No live channel');
                }
                $this->chat->probe($this->login, 10);
            }),
        ];
    }

    /** Master and first variant of the first live channel in a busy category; returns its first chunk URL. */
    private function firstLiveChunk(): string
    {
        $login = $this->twitch->getAllStreamsForCategory(self::PROBE_CATEGORY, [], 1)[0]['user_login'] ?? null;
        if (! is_string($login) || $login === '') {
            throw new RuntimeException('No live channel');
        }

        $this->login = strtolower($login);
        $variant = $this->playback->liveVariants(strtolower($login), refresh: true)[0];
        $playlist = MediaPlaylist::parse($this->playback->get($variant->url)->throw()->body());

        return $playlist->segments[0]->uri ?? throw new RuntimeException('Empty media playlist');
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
            Log::info('Twitch check failed', ['check' => $name, 'exception' => $e::class, 'error' => Redactor::message($e->getMessage())]);

            return ['check' => $name, 'ok' => false, 'detail' => $failure];
        }
    }
}
