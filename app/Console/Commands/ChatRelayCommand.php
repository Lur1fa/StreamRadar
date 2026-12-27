<?php

namespace App\Console\Commands;

use App\Services\Chat\ChatDemand;
use App\Services\Chat\ChatProbe;
use App\Services\Chat\ChatRelay;
use App\Services\Chat\SevenTvCosmetics;
use App\Services\Chat\SevenTvFeed;
use App\Services\Chat\WebSocketConnector;
use Illuminate\Console\Command;
use Ratchet\Client\WebSocket;
use React\EventLoop\Loop;
use Throwable;

class ChatRelayCommand extends Command
{
    protected $signature = 'chat:relay';

    protected $description = 'Hold one anonymous Twitch chat connection and broadcast chat for watched channels';

    private const BACKOFF = [1, 2, 4, 8, 16, 30];

    /** A connection must stay up this long before the reconnect backoff starts over. */
    private const HEALTHY_AFTER = 60;

    public function handle(ChatRelay $relay, ChatDemand $demand, SevenTvFeed $sevenTv, SevenTvCosmetics $cosmetics): int
    {
        $loop = Loop::get();
        $connector = WebSocketConnector::make($loop);
        /** @var WebSocket|null $conn */
        $conn = null;
        $lastFrameAt = microtime(true);
        $attempt = 0;
        $reconnectTimer = null;
        $lastReported = 0;
        $connectedAt = null;

        $send = function (array $lines) use (&$conn) {
            foreach ($lines as $line) {
                $conn?->send($line);
            }
        };

        $reconcile = function () use ($relay, $demand, $send, &$conn) {
            if ($conn === null) {
                return;
            }
            try {
                $plan = $relay->sync($demand->wanted(), microtime(true));
            } catch (Throwable $e) {
                $this->warn('Could not read chat demand: '.$e::class);

                return;
            }
            $send($relay->partCommands($plan['part']));
            $send($relay->joinCommands($plan['join']));
            if ($plan['join'] !== []) {
                $this->line('joined '.implode(',', $plan['join']));
            }
            if ($plan['part'] !== []) {
                $this->line('parted '.implode(',', $plan['part']));
            }
        };

        $connect = null;
        $scheduleReconnect = function () use (&$connect, &$attempt, &$reconnectTimer, $loop) {
            if ($reconnectTimer !== null) {
                return;
            }
            $delay = self::BACKOFF[min($attempt, count(self::BACKOFF) - 1)];
            $attempt++;
            $this->line("reconnecting in {$delay}s");
            $reconnectTimer = $loop->addTimer($delay, function () use (&$connect, &$reconnectTimer) {
                $reconnectTimer = null;
                $connect();
            });
        };

        $connect = function () use ($connector, $relay, &$conn, &$lastFrameAt, &$connectedAt, $send, $reconcile, $scheduleReconnect) {
            $connector(ChatProbe::URL, [], ['User-Agent' => config('relay.user_agent')])->then(
                function (WebSocket $ws) use ($relay, &$conn, &$lastFrameAt, &$connectedAt, $send, $reconcile, $scheduleReconnect) {
                    $conn = $ws;
                    $lastFrameAt = microtime(true);
                    $connectedAt = $lastFrameAt;
                    $relay->resetConnection();
                    $this->line('connected');

                    $ws->on('message', function ($frame) use ($relay, $send, $ws, &$lastFrameAt) {
                        $lastFrameAt = microtime(true);
                        try {
                            $send($relay->receive((string) $frame));
                        } catch (Throwable $e) {
                            // One bad frame must not kill the worker (or the connection).
                            $this->warn('could not process a frame: '.$e::class);

                            return;
                        }
                        if ($relay->reconnectRequested()) {
                            $ws->close();
                        }
                    });
                    $ws->on('close', function () use (&$conn, $ws, $scheduleReconnect) {
                        if ($conn === $ws) {
                            $conn = null;
                            $this->line('connection closed');
                            $scheduleReconnect();
                        }
                    });

                    $send($relay->handshake());
                    $reconcile();
                },
                function (Throwable $e) use ($scheduleReconnect) {
                    $this->warn('connect failed: '.WebSocketConnector::reason($e));
                    $scheduleReconnect();
                },
            );
        };

        $loop->addPeriodicTimer(5, $reconcile);
        // Badges and paints of chatters; chat does not depend on it.
        $cosmetics->onGain(fn (string $userId) => $relay->cosmetics($userId, $cosmetics->forUser($userId)));
        $sevenTv->start($loop, fn (string $line) => $this->line($line));
        $loop->addPeriodicTimer(5, fn () => $sevenTv->want($relay->roomIds()));
        $loop->addPeriodicTimer(30, function () use ($relay, &$conn, &$lastFrameAt, $send, $scheduleReconnect) {
            if ($conn === null) {
                return;
            }
            $action = $relay->keepalive(microtime(true), $lastFrameAt);
            if ($action === 'ping') {
                $send(['PING :tmi.twitch.tv']);
            } elseif ($action === 'reconnect') {
                // A dead path may never deliver a close event: drop the socket ourselves.
                $this->warn('no data from Twitch, reconnecting');
                $dead = $conn;
                $conn = null;
                $dead->close();
                $scheduleReconnect();
            }
        });
        // Only a connection that stayed up resets the backoff, so a flapping one keeps backing off.
        $loop->addPeriodicTimer(5, function () use (&$conn, &$connectedAt, &$attempt) {
            if ($conn !== null && $connectedAt !== null && microtime(true) - $connectedAt >= self::HEALTHY_AFTER) {
                $attempt = 0;
            }
        });
        $loop->addPeriodicTimer(0.25, fn () => $relay->flush());
        $loop->addPeriodicTimer(10, function () use ($relay, &$lastReported) {
            if ($relay->dispatched() !== $lastReported) {
                $lastReported = $relay->dispatched();
                $this->line("broadcast {$lastReported} batches in total");
            }
        });

        $stop = function () use ($loop, &$conn) {
            $this->line('stopping');
            $c = $conn;
            $conn = null;
            $c?->close();
            $loop->stop();
        };
        if (function_exists('pcntl_signal')) {
            $loop->addSignal(SIGTERM, $stop);
            $loop->addSignal(SIGINT, $stop);
        }

        $connect();
        $loop->run();

        return self::SUCCESS;
    }
}
