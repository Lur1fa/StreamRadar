<?php

namespace App\Services\Chat;

use Ratchet\Client\Connector;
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
        return new Connector($loop, new SocketConnector([
            'timeout' => 20,
            'dns' => config('relay.dns_resolver') ?: true,
        ], $loop));
    }
}
