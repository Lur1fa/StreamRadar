<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Starts a signed-in session the same way for every sign-in path (password,
 * SSO, first-admin setup).
 */
final class SessionLogin
{
    public const PROVIDER_LOCAL = 'local';

    public const PROVIDER_OIDC = 'oidc';

    /** Session key: when the session was signed in, as a timestamp. */
    public const STARTED_AT = 'auth.started_at';

    public static function start(Request $request, User $user, string $provider): void
    {
        // A fresh session id, so a session id planted before sign-in is worthless.
        $request->session()->regenerate();
        Auth::login($user, remember: false);
        // Read on sign-out to decide whether to end the SSO session too.
        $request->session()->put('auth.provider', $provider);
        $request->session()->put(self::STARTED_AT, now()->timestamp);
        $user->forceFill(['last_login_at' => now()])->save();
        Log::notice('Signed in', ['user_id' => $user->id, 'provider' => $provider, 'ip' => $request->ip()]);
    }
}
