<?php

namespace App\Http\Middleware;

use App\Services\Auth\SessionLogin;
use App\Services\Relay\RelaySession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a session whose account was disabled or that reached its maximum
 * age. Works with every session driver, unlike deleting the session rows.
 */
class EndStaleSessions
{
    public function __construct(private RelaySession $relay) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! ($user->isDisabled() || $this->tooOld($request))) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $response = $request->expectsJson()
            ? response()->json(['message' => 'Unauthenticated.'], 401)
            : redirect()->guest(route('login'));
        $response->headers->setCookie($this->relay->forget());

        return $response;
    }

    private function tooOld(Request $request): bool
    {
        $maxDays = (int) config('security.session_max_days', 30);
        $startedAt = $request->session()->get(SessionLogin::STARTED_AT);

        if (! is_int($startedAt)) {
            $request->session()->put(SessionLogin::STARTED_AT, now()->timestamp);

            return false;
        }

        return $maxDays > 0 && now()->timestamp - $startedAt >= $maxDays * 86400;
    }
}
