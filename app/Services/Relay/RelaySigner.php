<?php

namespace App\Services\Relay;

/**
 * Signs relay paths. The signature equals nginx's
 * secure_link_md5 "<payload> <secret>" (base64url, no padding).
 */
class RelaySigner
{
    public function sign(string $payload): string
    {
        return rtrim(strtr(base64_encode(md5($payload.' '.config('relay.secret'), true)), '+/', '-_'), '=');
    }

    public function verify(string $payload, string $signature): bool
    {
        return hash_equals($this->sign($payload), $signature);
    }
}
