<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\GitVersion;
use App\Support\LanguageFlags;
use App\Support\Preferences;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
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
            ...($user ? ['app' => function () {
                $version = self::appVersion();

                return [
                    'version' => $version,
                    'version_url' => self::versionUrl($version),
                    'repository' => self::REPOSITORY_URL,
                ];
            }] : []),
            // Display preferences every page reads (Settings → Display). Partial reloads get them too: what the
            // browser would keep instead can be older than the account, on a page restored by Back.
            'display' => Inertia::always($user ? fn () => [
                'language' => UserSetting::get($user, 'language_display', Setting::DEFAULTS['language_display']) === 'flag' ? 'flag' : 'code',
                'flags' => (object) LanguageFlags::resolve(UserSetting::get($user, 'language_flags')),
                'color' => self::offered($user, 'color_scheme', Setting::COLOR_SCHEMES),
                'design' => self::offered($user, 'design', Setting::DESIGNS),
            ] : null),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'undo' => $request->session()->get('undo'),
            ],
        ];
    }

    /**
     * app.blade.php writes this into the page, so anything else that is stored counts as the default.
     *
     * @param  list<string>  $choices
     */
    private static function offered(User $user, string $key, array $choices): string
    {
        $value = UserSetting::get($user, $key);

        return in_array($value, $choices, true) ? $value : Setting::DEFAULTS[$key];
    }

    /**
     * Where a version lives in the repository: a release tag ("1.4.0") or a commit ("main-f5e35b9", "sha-f5e35b9",
     * git describe's "1.3.0-4-gf5e35b9" or a bare hash). Null for anything else, such as "dev".
     */
    public static function versionUrl(string $version): ?string
    {
        if (preg_match('/(?:^|-g?)([0-9a-f]{7,40})$/', $version, $m)) {
            return self::REPOSITORY_URL.'/commit/'.$m[1];
        }

        if (preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $version)) {
            return self::REPOSITORY_URL.'/releases/tag/'.$version;
        }

        return null;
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
