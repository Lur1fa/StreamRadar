<?php

namespace App\Services\Chat;

use App\Events\ChatEvents;
use App\Support\Twitch;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Core of the chat relay worker: IRC lines in, batched broadcasts out. No sockets here. */
class ChatRelay
{
    public const MAX_BATCH_BYTES = 8000;

    private const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var array<string, list<array<string, mixed>>> */
    private array $buffers = [];

    private bool $reconnect = false;

    private int $batches = 0;

    public function __construct(private ChatEventMapper $mapper) {}

    /** @return list<string> */
    public function handshake(): array
    {
        return [
            'CAP REQ :twitch.tv/tags twitch.tv/commands',
            'NICK justinfan'.random_int(1000, 99999),
        ];
    }

    /**
     * @param  list<string>  $wanted
     * @param  list<string>  $joined
     * @return array{join: list<string>, part: list<string>}
     */
    public function reconcile(array $wanted, array $joined, int $maxJoins = 10): array
    {
        $wanted = array_values(array_unique(array_filter($wanted, fn ($l) => $this->validLogin($l))));
        $join = array_values(array_diff($wanted, $joined));
        sort($join);
        $part = array_values(array_diff($joined, $wanted));
        sort($part);

        return ['join' => array_slice($join, 0, max(0, $maxJoins)), 'part' => $part];
    }

    /**
     * @param  list<string>  $logins
     * @return list<string>
     */
    public function joinCommands(array $logins): array
    {
        return $this->commands('JOIN', $logins);
    }

    /**
     * @param  list<string>  $logins
     * @return list<string>
     */
    public function partCommands(array $logins): array
    {
        return $this->commands('PART', $logins);
    }

    /** @return list<string> Lines to send back to Twitch. */
    public function receive(string $frame): array
    {
        $replies = [];

        foreach (preg_split('/\r?\n/', $frame) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $message = IrcMessage::parse($line);
            if ($message === null) {
                continue;
            }

            if ($message->command === 'PING') {
                $replies[] = 'PONG :'.($message->trailing ?? '');
            } elseif ($message->command === 'RECONNECT') {
                $this->reconnect = true;
            } elseif (($event = $this->mapper->map($message)) !== null) {
                $channel = (string) ($event['channel'] ?? '');
                if ($this->validLogin($channel)) {
                    $this->buffers[strtolower($channel)][] = $this->scrub($event);
                }
            }
        }

        return $replies;
    }

    public function flush(): void
    {
        $buffers = $this->buffers;
        $this->buffers = [];

        foreach ($buffers as $login => $events) {
            foreach ($this->batches($events) as $batch) {
                try {
                    ChatEvents::dispatch((string) $login, $batch);
                    $this->batches++;
                } catch (Throwable $e) {
                    // Reverb briefly down or a bad payload: drop this batch, keep the worker alive.
                    Log::warning('Chat broadcast failed', ['exception' => $e::class]);
                }
            }
        }
    }

    public function reconnectRequested(): bool
    {
        return $this->reconnect;
    }

    /** A new connection starts clean: stale events and the reconnect flag are dropped. */
    public function resetConnection(): void
    {
        $this->reconnect = false;
        $this->buffers = [];
    }

    /** Number of batches broadcast so far. */
    public function dispatched(): int
    {
        return $this->batches;
    }

    /**
     * Greedy batches of at most MAX_BATCH_BYTES of JSON; an event over the limit goes alone.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<list<array<string, mixed>>>
     */
    private function batches(array $events): array
    {
        $batches = [];
        $current = [];
        $size = 2;

        foreach ($events as $event) {
            $bytes = strlen((string) json_encode($event, self::JSON_FLAGS)) + 1;

            if ($current !== [] && $size + $bytes > self::MAX_BATCH_BYTES) {
                $batches[] = $current;
                $current = [];
                $size = 2;
            }

            $current[] = $event;
            $size += $bytes;
        }

        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /** @param list<string> $logins @return list<string> */
    private function commands(string $verb, array $logins): array
    {
        return array_map(
            fn (array $chunk) => $verb.' '.implode(',', array_map(fn ($l) => '#'.$l, $chunk)),
            array_chunk(array_values($logins), 10),
        );
    }

    private function validLogin(string $login): bool
    {
        return preg_match(Twitch::LOGIN_PATTERN, $login) === 1 && ! str_contains($login, "\n");
    }

    /** Invalid UTF-8 in chat text must never break JSON encoding downstream. */
    private function scrub(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_scrub($value, 'UTF-8');
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->scrub($v), $value);
        }

        return $value;
    }
}
