<?php

namespace App\Http\Middleware;

use App\Support\GitVersion;
use App\Support\Preferences;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    public const REPOSITORY_URL = 'https://github.com/Lur1fa/StreamRadar';

    /** Cache key of the last successful `git describe`. */
    private const GIT_VERSION_CACHE_KEY = 'app.version.git';

    /** Cache key that holds off git for a while after it failed. */
    private const GIT_FAILED_CACHE_KEY = 'app.version.git-failed';

    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user?->toPublicArray(),
            ],
            // Public key of the Reverb app; the browser connects to this origin.
            'realtime' => $user ? ['key' => config('reverb.apps.apps.0.key')] : null,
            // Chat and player options of the account, read by the chat and the player on every page.
            ...($user ? ['prefs' => fn () => Preferences::forUser($user)] : []),
            // Shown in the account menu, so only signed-in users get it.
            ...($user ? ['app' => fn () => [
                'version' => self::appVersion(),
                'repository' => self::REPOSITORY_URL,
            ]] : []),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ];
    }

    /**
     * Configured version (APP_VERSION, set in Docker images), else `git describe`, else 'dev'.
     *
     * A git result is kept for an hour, so a git-checkout install shows a new version soon after
     * an update. A failed lookup shows 'dev' and is retried after five minutes.
     */
    private static function appVersion(): string
    {
        $configured = config('app.version');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $cached = Cache::get(self::GIT_VERSION_CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (Cache::has(self::GIT_FAILED_CACHE_KEY)) {
            return 'dev';
        }

        $version = app(GitVersion::class)();

        if ($version === null) {
            Cache::put(self::GIT_FAILED_CACHE_KEY, true, now()->addMinutes(5));

            return 'dev';
        }

        Cache::put(self::GIT_VERSION_CACHE_KEY, $version, now()->addHour());

        return $version;
    }
}
