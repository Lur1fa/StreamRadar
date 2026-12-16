<?php

namespace App\Support;

class DerivedSecret
{
    /** Lowercase hex secret derived from APP_KEY for one purpose. */
    public static function fromAppKey(string $purpose, int $length = 64): string
    {
        return substr(hash_hmac('sha256', $purpose, (string) env('APP_KEY')), 0, $length);
    }
}
