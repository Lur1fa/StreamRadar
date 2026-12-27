<?php

namespace App\Services\Chat;

use App\Support\Redactor;
use Ratchet\Client\Connector;
use React\Dns\Resolver\Factory;
use React\EventLoop\LoopInterface;
use React\Socket\Connector as SocketConnector;
use Throwable;

class WebSocketConnector
{
    /**
     * Looks up host names at DNS_RESOLVER. Without it, /etc/resolv.conf is read once, here:
     * a connector that is kept misses later changes to that file.
     */
    public static function make(LoopInterface $loop): Connector
    {
        $server = (string) config('relay.dns_resolver');

        return new Connector($loop, new SocketConnector([
            'timeout' => 20,
            // Not cached: the cache keeps a failed lookup for a minute, although the server may have come up.
            'dns' => $server === '' ? true : (new Factory)->create($server, $loop),
        ], $loop));
    }

    /** Why a connection failed, for the log. Only the first line: a refused handshake holds the whole response. */
    public static function reason(Throwable $e): string
    {
        return strtok(Redactor::message($e->getMessage()), "\r\n") ?: $e::class;
    }
}
