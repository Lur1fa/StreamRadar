<?php

namespace App\Services\Chat;

use Ratchet\Client\WebSocket;
use React\EventLoop\Loop;
use RuntimeException;

/** Connects to Twitch chat anonymously, joins one channel and waits for a PRIVMSG or ROOMSTATE. */
class ChatProbe
{
    public const URL = 'wss://irc-ws.chat.twitch.tv:443';

    public function probe(string $login, int $timeoutSeconds = 10): void
    {
        $loop = Loop::get();
        $relay = new ChatRelay(app(ChatEventMapper::class));
        $seen = false;
        $error = null;
        /** @var WebSocket|null $conn */
        $conn = null;

        $timer = $loop->addTimer($timeoutSeconds, function () use ($loop, &$conn) {
            $conn?->close();
            $loop->stop();
        });

        WebSocketConnector::make($loop)(self::URL, [], ['User-Agent' => config('relay.user_agent')])->then(
            function (WebSocket $ws) use ($relay, $login, $loop, $timer, &$seen, &$conn) {
                $conn = $ws;
                $ws->on('message', function ($frame) use ($ws, $loop, $timer, &$seen) {
                    foreach (preg_split('/\r?\n/', (string) $frame) ?: [] as $line) {
                        $m = IrcMessage::parse($line);
                        if ($m === null) {
                            continue;
                        }
                        if ($m->command === 'PING') {
                            $ws->send('PONG :'.($m->trailing ?? ''));
                        } elseif (in_array($m->command, ['PRIVMSG', 'ROOMSTATE'], true)) {
                            $seen = true;
                            $loop->cancelTimer($timer);
                            $ws->close();
                            $loop->stop();

                            return;
                        }
                    }
                });
                foreach ([...$relay->handshake(), ...$relay->joinCommands([$login])] as $line) {
                    $ws->send($line);
                }
            },
            function (\Throwable $e) use ($loop, $timer, &$error) {
                $error = $e;
                $loop->cancelTimer($timer);
                $loop->stop();
            },
        );

        $loop->run();

        if (! $seen) {
            throw new RuntimeException(match (true) {
                $error !== null => 'connect failed: '.WebSocketConnector::reason($error),
                $conn === null => 'No connection within the time limit',
                default => 'No chat message within the time limit',
            });
        }
    }
}
