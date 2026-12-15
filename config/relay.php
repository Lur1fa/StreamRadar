<?php

use App\Support\DerivedSecret;

return [
    'secret' => DerivedSecret::fromAppKey('streamradar-relay'),

    'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',

    'image_hosts' => ['static-cdn.jtvnw.net', 'cdn.betterttv.net', 'cdn.frankerfacez.com', 'cdn.7tv.app'],

    'video_host_suffix' => '.ttvnw.net',

    'cookie' => 'sr_relay',

    'live_chunk_ttl' => 600,

    'php_fallback' => env('RELAY_PHP_FALLBACK', env('APP_ENV') !== 'production'),
];
