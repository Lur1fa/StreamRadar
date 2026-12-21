<?php

namespace App\Services\Chat;

use Closure;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use React\EventLoop\LoopInterface;
use Throwable;

/**
 * 7TV's event API for the watched channels, on the chat relay's loop. It only adds
 * cosmetics: when 7TV is away it retries on its own and chat goes on without it.
 * No presence is sent, so 7TV learns which channels are watched but not by whom.
 */
class SevenTvFeed
{
    public const URL = 'wss://events.7tv.io/v3';

    private const TYPES = ['entitlement.*', 'cosmetic.*', 'emote_set.*'];

    /** 7TV allows 500 subscriptions per connection; a channel takes three. */
    private const MAX_CHANNELS = 160;

    private const BACKOFF = [1, 2, 4, 8, 16, 32, 60];

    private const HEALTHY_AFTER = 60;

    private const DEFAULT_HEARTBEAT_MS = 45000;

    private const HELLO = 1;

    private const DISPATCH = 0;

    private const RECONNECT = 4;

    /** @var array<string, true> channel id => subscribed on this connection */
    private array $subscribed = [];

    /** @var list<string> */
    private array $wanted = [];

    private ?LoopInterface $loop = null;

    private ?Closure $log = null;

    private ?WebSocket $conn = null;

    private bool $connecting = false;

    private int $attempt = 0;

    private float $connectedAt = 0;

    private float $lastFrameAt = 0;

    private int $heartbeatMs = self::DEFAULT_HEARTBEAT_MS;

    public function __construct(private SevenTvCosmetics $cosmetics) {}

    /** @param  Closure(string): void  $log */
    public function start(LoopInterface $loop, Closure $log): void
    {
        $this->loop = $loop;
        $this->log = $log;
        $loop->addPeriodicTimer(15, function () {
            if ($this->conn !== null && $this->stale(microtime(true))) {
                $this->drop('no data from 7TV');
            }
        });
    }

    /**
     * The channels to follow now (Twitch ids). Connects for the first one, and
     * disconnects when none is left.
     *
     * @param  list<string>  $channelIds
     */
    public function want(array $channelIds): void
    {
        $this->wanted = array_slice(array_values(array_unique($channelIds)), 0, self::MAX_CHANNELS);

        if ($this->wanted === []) {
            $conn = $this->conn;
            $this->conn = null;
            $conn?->close();
        } elseif ($this->conn !== null) {
            $this->send($this->plan());
        } elseif (! $this->connecting) {
            $this->connect();
        }
    }

    /**
     * Subscribe and unsubscribe frames that bring this connection to the wanted channels.
     *
     * @return list<string>
     */
    public function plan(): array
    {
        $frames = [];
        foreach (array_map('strval', array_keys($this->subscribed)) as $id) {
            if (! in_array($id, $this->wanted, true)) {
                unset($this->subscribed[$id]);
                array_push($frames, ...$this->frames(36, $id));
            }
        }
        foreach ($this->wanted as $id) {
            if (! isset($this->subscribed[$id])) {
                $this->subscribed[$id] = true;
                array_push($frames, ...$this->frames(35, $id));
            }
        }

        return $frames;
    }

    /** False when 7TV asks for a new connection. */
    public function receive(string $frame): bool
    {
        $this->lastFrameAt = microtime(true);
        $message = json_decode($frame, true);
        if (! is_array($message) || ! is_array($message['d'] ?? null)) {
            return true;
        }

        $op = $message['op'] ?? null;
        if ($op === self::HELLO) {
            $this->heartbeatMs = max(1000, (int) ($message['d']['heartbeat_interval'] ?? self::DEFAULT_HEARTBEAT_MS));
        } elseif ($op === self::DISPATCH) {
            $this->cosmetics->handle($message['d']);
        }

        return $op !== self::RECONNECT;
    }

    /** Three missed heartbeats: the connection is dead even if nothing closed it. */
    public function stale(float $now): bool
    {
        return $now - $this->lastFrameAt > 3 * $this->heartbeatMs / 1000;
    }

    /** Seconds to wait before the next connection. */
    public function nextDelay(float $now): int
    {
        if ($this->connectedAt > 0 && $now - $this->connectedAt >= self::HEALTHY_AFTER) {
            $this->attempt = 0;
        }
        $this->connectedAt = 0;

        return self::BACKOFF[min($this->attempt++, count(self::BACKOFF) - 1)];
    }

    private function connect(): void
    {
        $this->connecting = true;
        (new Connector($this->loop))(self::URL, [], ['User-Agent' => config('relay.user_agent')])->then(
            function (WebSocket $ws) {
                $this->connecting = false;
                $this->conn = $ws;
                $this->subscribed = [];
                $this->connectedAt = $this->lastFrameAt = microtime(true);
                ($this->log)('7TV connected');

                $ws->on('message', function ($frame) use ($ws) {
                    if ($this->conn !== $ws) {
                        return;
                    }
                    try {
                        $keep = $this->receive((string) $frame);
                    } catch (Throwable $e) {
                        ($this->log)('could not process a 7TV event: '.$e::class);

                        return;
                    }
                    if (! $keep) {
                        $this->drop('7TV asked for a new connection');
                    }
                });
                $ws->on('close', function () use ($ws) {
                    if ($this->conn === $ws) {
                        $this->drop('7TV connection closed');
                    }
                });

                $this->want($this->wanted);
            },
            fn (Throwable $e) => $this->retry('7TV connect failed: '.$e::class),
        );
    }

    private function drop(string $why): void
    {
        $conn = $this->conn;
        $this->conn = null;
        $conn?->close();
        $this->retry($why);
    }

    /** `connecting` stays on while waiting, so want() does not connect as well. */
    private function retry(string $why): void
    {
        $this->connecting = true;
        $delay = $this->nextDelay(microtime(true));
        ($this->log)("{$why}, reconnecting in {$delay}s");
        $this->loop->addTimer($delay, function () {
            $this->connecting = false;
            $this->want($this->wanted);
        });
    }

    /** @return list<string> */
    private function frames(int $op, string $channelId): array
    {
        return array_map(fn (string $type) => json_encode(['op' => $op, 'd' => [
            'type' => $type,
            'condition' => ['ctx' => 'channel', 'platform' => 'TWITCH', 'id' => $channelId],
        ]]), self::TYPES);
    }

    /** @param  list<string>  $frames */
    private function send(array $frames): void
    {
        foreach ($frames as $frame) {
            $this->conn?->send($frame);
        }
    }
}
