<?php

use App\Support\ChatPort;
use App\Support\DerivedSecret;

return [

    'default' => env('BROADCAST_CONNECTION', 'reverb'),

    'connections' => [

        // Reverb runs next to PHP in the same container: events are published
        // to its HTTP API on loopback, which nginx never exposes.
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY', DerivedSecret::fromAppKey('reverb-key', 20)),
            'secret' => env('REVERB_APP_SECRET', DerivedSecret::fromAppKey('reverb-secret', 40)),
            'app_id' => env('REVERB_APP_ID', DerivedSecret::fromAppKey('reverb-app-id', 12)),
            'options' => [
                'host' => '127.0.0.1',
                'port' => ChatPort::fromEnv(),
                'scheme' => 'http',
                'useTLS' => false,
                // Reverb is on loopback: fail fast so a hung server cannot stall the chat worker.
                // The Pusher SDK passes this 'timeout' on every request, overriding any Guzzle default.
                'timeout' => 2,
            ],
            // connect_timeout is not a Pusher setting, so it still goes through Guzzle options.
            'client_options' => ['connect_timeout' => 1],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
