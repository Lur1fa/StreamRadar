<?php

namespace App\Http\Middleware;

use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\UserSetting;
use App\Support\GitVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    public const REPOSITORY_URL = 'https://github.com/Lur1fa/StreamRadar';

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
            // Counts of the signed-in account's own data.
            'stats' => fn () => $user ? [
                'categories_count' => Category::ownedBy($user)->where('is_active', true)->count(),
                'streams_count' => Stream::ownedBy($user)->count(),
                'alerts_count' => AlertRule::ownedBy($user)->where('is_active', true)->count(),
                'blacklist_count' => BlacklistRule::ownedBy($user)->count(),
            ] : null,
            'appSettings' => fn () => [
                'theme' => $user ? UserSetting::get($user, 'theme', 'system') : 'system',
                'last_sync_at' => $user ? Setting::get('last_sync_at') : null,
                'sync_frequency_minutes' => Setting::syncFrequencyMinutes(),
            ],
            'app' => fn () => [
                'version' => self::appVersion(),
                'repository' => self::REPOSITORY_URL,
            ],
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ],
        ];
    }

    /** Configured version, else `git describe`, else 'dev'. */
    private static function appVersion(): string
    {
        $configured = config('app.version');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        // One git lookup per install, not per request.
        return Cache::rememberForever('app.version.git', fn () => app(GitVersion::class)() ?? 'dev');
    }
}
