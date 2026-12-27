<?php

namespace App\Support;

class ChatPort
{
    /** As written in the environment: relay:render-nginx refuses an invalid port before the chat server starts. */
    public static function fromEnv(): string
    {
        $port = trim((string) env('REVERB_SERVER_PORT'));

        return $port === '' ? '8080' : $port;
    }
}
