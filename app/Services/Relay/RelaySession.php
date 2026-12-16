<?php

namespace App\Services\Relay;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class RelaySession
{
    public function token(Request $request): string
    {
        $session = $request->session();

        if (! is_string($token = $session->get('relay_token')) || $token === '') {
            $token = bin2hex(random_bytes(16));
            $session->put('relay_token', $token);
        }

        return $token;
    }

    public function cookie(string $token): Cookie
    {
        return new Cookie(
            name: config('relay.cookie'),
            value: $token,
            expire: time() + (int) config('session.lifetime') * 60,
            path: '/relay/',
            secure: (bool) config('session.secure'),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }
}
