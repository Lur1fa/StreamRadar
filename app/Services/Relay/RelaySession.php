<?php

namespace App\Services\Relay;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class RelaySession
{
    /**
     * Derived from the session id, so that requests running side by side in a new session, of which
     * only the last one's session data is kept, still agree on the token.
     */
    public function token(Request $request): string
    {
        $session = $request->session();

        if (! is_string($token = $session->get('relay_token')) || $token === '') {
            $token = substr(hash_hmac('sha256', 'relay-session:'.$session->getId(), config('relay.secret')), 0, 32);
            $session->put('relay_token', $token);
        }

        return $token;
    }

    /**
     * The cookie must outlive the signed VOD and clip links it validates: a
     * finished VOD's playlists are fetched once, so nothing re-sets it while
     * the viewer keeps watching.
     */
    public function lifetime(): int
    {
        return max((int) config('session.lifetime') * 60, (int) config('relay.vod_ttl'));
    }

    public function cookie(string $token): Cookie
    {
        return $this->build($token, time() + $this->lifetime());
    }

    /** Expires the cookie, with the same path and attributes it was set with. */
    public function forget(): Cookie
    {
        return $this->build('', 1);
    }

    private function build(string $value, int $expire): Cookie
    {
        return new Cookie(
            name: config('relay.cookie'),
            value: $value,
            expire: $expire,
            path: '/relay/',
            secure: (bool) config('session.secure'),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_LAX,
        );
    }
}
