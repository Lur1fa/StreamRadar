<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Three layers of brute-force protection for the password login:
 *
 *  1. A cap per client address across all accounts (sliding window).
 *  2. A progressive lockout per account and client address: after N failures
 *     that address is locked out of the account for a base period that doubles
 *     on every further failure, up to a maximum. Other addresses can still
 *     sign in, so a stranger cannot lock the owner out.
 *  3. The same lockout per account over all addresses, with a much higher
 *     threshold, against guessing from many addresses.
 *
 * Counters are keyed by the *submitted* identifier, so non-existent accounts
 * are throttled exactly like real ones.
 */
class LoginRateLimiter
{
    public function secondsUntilAllowed(string $identifier, string $ip): int
    {
        $ipKey = $this->ipKey($ip);
        if (RateLimiter::tooManyAttempts($ipKey, $this->cfg('ip_max_attempts', 20))) {
            return max(1, RateLimiter::availableIn($ipKey));
        }

        $lockedUntil = max(
            (int) Cache::get($this->lockKey($this->clientScope($identifier, $ip)), 0),
            (int) Cache::get($this->lockKey($this->accountScope($identifier)), 0),
        );

        return max(0, $lockedUntil - time());
    }

    public function recordFailure(string $identifier, string $ip): void
    {
        RateLimiter::hit($this->ipKey($ip), $this->cfg('ip_decay_seconds', 900));

        $ttl = $this->cfg('attempt_ttl_seconds', 86400);

        $client = $this->clientScope($identifier, $ip);
        $attempts = (int) Cache::get($this->attemptsKey($client), 0) + 1;
        Cache::put($this->attemptsKey($client), $attempts, $ttl);
        $this->lockAfter($client, $attempts, $this->cfg('lockout_threshold', 5));

        // A fixed window: one persistent address must not add up to the account threshold over days.
        $account = $this->accountScope($identifier);
        $this->lockAfter($account, RateLimiter::hit($this->attemptsKey($account), $ttl), $this->cfg('account_lockout_threshold', 100));
    }

    /** After a successful sign-in. Lockouts of other addresses stay. */
    public function clear(string $identifier, string $ip): void
    {
        RateLimiter::clear($this->ipKey($ip));

        foreach ([$this->clientScope($identifier, $ip), $this->accountScope($identifier)] as $scope) {
            RateLimiter::clear($this->attemptsKey($scope));
            Cache::forget($this->lockKey($scope));
        }
    }

    /** Ends every lockout of the account, for all addresses. */
    public function clearAccount(string $identifier): void
    {
        // The addresses are not known here, so their counters are abandoned instead of deleted.
        Cache::put($this->generationKey($identifier), Str::random(16), $this->cfg('attempt_ttl_seconds', 86400));
    }

    private function lockAfter(string $scope, int $attempts, int $threshold): void
    {
        if ($attempts < $threshold) {
            return;
        }

        $base = $this->cfg('lockout_base_seconds', 60);
        $max = $this->cfg('lockout_max_seconds', 3600);
        $seconds = (int) min($max, $base * (2 ** min(20, $attempts - $threshold)));
        Cache::put($this->lockKey($scope), time() + $seconds, $seconds + 5);
    }

    private function accountScope(string $identifier): string
    {
        return sha1(strtolower(trim($identifier)).'|'.Cache::get($this->generationKey($identifier), ''));
    }

    private function clientScope(string $identifier, string $ip): string
    {
        return $this->accountScope($identifier).':'.sha1($this->network($ip));
    }

    /** An IPv6 client usually has a whole /64, so that counts as one address. */
    private function network(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) === 4 || str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return $ip;
        }

        return bin2hex(substr($packed, 0, 8));
    }

    private function ipKey(string $ip): string
    {
        return 'login:ip:'.sha1($this->network($ip));
    }

    private function generationKey(string $identifier): string
    {
        return 'login:generation:'.sha1(strtolower(trim($identifier)));
    }

    private function attemptsKey(string $scope): string
    {
        return 'login:attempts:'.$scope;
    }

    private function lockKey(string $scope): string
    {
        return 'login:lock:'.$scope;
    }

    private function cfg(string $key, int $default): int
    {
        return (int) config("security.login.{$key}", $default);
    }
}
