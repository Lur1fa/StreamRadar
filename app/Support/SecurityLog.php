<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Log lines for events that matter after a break-in: who changed what, from
 * which address. Accounts are named by id, never by e-mail address.
 */
final class SecurityLog
{
    /** @param array<string, mixed> $context */
    public static function event(string $message, array $context = []): void
    {
        $byRequest = request()->route() !== null;

        Log::notice($message, [
            ...$context,
            'by' => $byRequest ? Auth::id() : 'console',
            ...($byRequest ? ['ip' => request()->ip()] : []),
        ]);
    }

    /** Covers every way to change an account: the Users page, SSO, setup and the user:* commands. */
    public static function watchAccounts(): void
    {
        User::created(fn (User $user) => self::event('Account created', ['user_id' => $user->id, 'role' => $user->role]));
        User::deleted(fn (User $user) => self::event('Account deleted', ['user_id' => $user->id]));
        User::updated(function (User $user) {
            if ($user->wasChanged('role')) {
                self::event('Account role changed', ['user_id' => $user->id, 'role' => $user->role]);
            }
            if ($user->wasChanged('password')) {
                self::event('Account password changed', ['user_id' => $user->id]);
            }
            if ($user->wasChanged('disabled_at')) {
                self::event($user->isDisabled() ? 'Account disabled' : 'Account enabled', ['user_id' => $user->id]);
            }
        });
    }
}
