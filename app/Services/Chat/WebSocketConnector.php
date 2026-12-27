<?php

namespace App\Services\Chat;

use Ratchet\Client\Connector;
use React\Dns\Resolver\Factory;
use React\EventLoop\LoopInterface;
use React\Socket\Connector as SocketConnector;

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
}
