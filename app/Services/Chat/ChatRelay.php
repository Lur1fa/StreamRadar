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

    /** @var array<string, array<string, mixed>> cosmetics events for the next flush, one per user */
    private array $cosmetics = [];

    private bool $reconnect = false;

    private int $batches = 0;

    /** @var array<string, true> Channels Twitch confirmed (JOIN echo or ROOMSTATE). */
    private array $joined = [];

    /** @var array<string, float> JOINs sent but not confirmed yet, login => time sent. */
    private array $pending = [];

    /** @var array<string, string> login => Twitch id, from ROOMSTATE. */
    private array $rooms = [];

    private ?float $lastJoinAt = null;

    public const JOIN_INTERVAL = 5.0;

    public const JOIN_CONFIRM_TIMEOUT = 15.0;

    public const PING_AFTER = 240.0;

    public const RECONNECT_AFTER = 360.0;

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

    /**
     * Joins and parts to send now. At most $maxJoins channels per JOIN_INTERVAL; a JOIN
     * Twitch has not confirmed within JOIN_CONFIRM_TIMEOUT is sent again.
     *
     * @param  list<string>  $wanted
     * @return array{join: list<string>, part: list<string>}
     */
    public function sync(array $wanted, float $now, int $maxJoins = 10): array
    {
        foreach ($this->pending as $login => $sentAt) {
            if ($now - $sentAt >= self::JOIN_CONFIRM_TIMEOUT) {
                unset($this->pending[$login]);
            }
        }

        $known = array_map('strval', array_keys($this->joined + $this->pending));
        $plan = $this->reconcile($wanted, $known, $maxJoins);

        foreach ($plan['part'] as $login) {
            unset($this->joined[$login], $this->pending[$login], $this->rooms[$login]);
        }

        if ($this->lastJoinAt !== null && $now - $this->lastJoinAt < self::JOIN_INTERVAL) {
            $plan['join'] = [];
        }
        foreach ($plan['join'] as $login) {
            $this->pending[$login] = $now;
        }
        if ($plan['join'] !== []) {
            $this->lastJoinAt = $now;
        }

        return $plan;
    }

    /** What to do about a connection that has been silent since $lastFrameAt. */
    public function keepalive(float $now, float $lastFrameAt): string
    {
        $silent = $now - $lastFrameAt;

        return match (true) {
            $silent >= self::RECONNECT_AFTER => 'reconnect',
            $silent >= self::PING_AFTER => 'ping',
            default => 'none',
        };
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
            } elseif ($message->command === 'JOIN') {
                $this->confirm(ltrim($message->params[0] ?? '', '#'));
            } elseif (($event = $this->mapper->map($message)) !== null) {
                if ($message->command === 'ROOMSTATE') {
                    $this->confirm((string) ($event['channel'] ?? ''));
                    $this->rooms[strtolower((string) $event['channel'])] ??= $message->tags['room-id'] ?? '';
                }
                $channel = (string) ($event['channel'] ?? '');
                if ($this->validLogin($channel)) {
                    $this->buffers[strtolower($channel)][] = $this->scrub($event);
                }
            }
        }

        return $replies;
    }

    /** Seconds between "Chat broadcast failed" log lines. */
    private const WARN_INTERVAL = 30;

    private ?float $lastWarnAt = null;

    private int $suppressedWarnings = 0;

    public function flush(?float $now = null): void
    {
        $now ??= microtime(true);
        $buffers = $this->buffers;
        $this->buffers = [];
        foreach ($this->cosmetics === [] ? [] : array_keys($this->joined) as $login) {
            // After the messages, which may have been read before the change.
            foreach ($this->cosmetics as $event) {
                $buffers[$login][] = $event + ['channel' => (string) $login];
            }
        }
        $this->cosmetics = [];

        foreach ($buffers as $login => $events) {
            foreach ($this->batches($events) as $batch) {
                try {
                    ChatEvents::dispatch((string) $login, $batch);
                    $this->batches++;
                } catch (Throwable $e) {
                    // Reverb briefly down or a bad payload: drop this batch, keep the worker alive.
                    // Rate-limited: a Reverb outage would otherwise log on every 0.25 s flush.
                    if ($this->lastWarnAt === null || $now - $this->lastWarnAt >= self::WARN_INTERVAL) {
                        Log::warning('Chat broadcast failed', ['exception' => $e::class, 'error' => WebSocketConnector::reason($e), 'suppressed' => $this->suppressedWarnings]);
                        $this->lastWarnAt = $now;
                        $this->suppressedWarnings = 0;
                    } else {
                        $this->suppressedWarnings++;
                    }
                }
            }
        }
    }

    /** @return list<string> Twitch ids of the joined channels. */
    public function roomIds(): array
    {
        return array_values(array_filter($this->rooms));
    }

    /**
     * New 7TV cosmetics of a user, for their messages already on screen. 7TV does not say
     * in which channel, so every joined one gets them.
     *
     * @param  array{badge: ?array<string, string>, paint: ?string, emote_set: ?string}  $cosmetics
     */
    public function cosmetics(string $userId, array $cosmetics): void
    {
        // Badge, paint and emotes arrive one after the other: only the last state is sent.
        $this->cosmetics["u{$userId}"] = ['type' => 'cosmetics', 'user_id' => $userId, ...$cosmetics];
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
        $this->cosmetics = [];
        $this->joined = [];
        $this->pending = [];
        $this->rooms = [];
        $this->lastJoinAt = null;
    }

    private function confirm(string $login): void
    {
        $login = strtolower($login);
        if (isset($this->pending[$login])) {
            unset($this->pending[$login]);
            $this->joined[$login] = true;
        }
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
