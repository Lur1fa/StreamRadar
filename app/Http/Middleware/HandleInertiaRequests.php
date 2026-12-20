<?php

namespace App\Http\Middleware;

use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\UserSetting;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Symfony\Component\Process\Process;
use Throwable;

class HandleInertiaRequests extends Middleware
{
    public const REPOSITORY_URL = 'https://github.com/Lur1fa/StreamRadar';

    /** `git describe` result, looked up at most once per process. */
    private static ?string $gitVersion = null;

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
            'app' => [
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

        return self::$gitVersion ??= self::describeGit() ?? 'dev';
    }

    private static function describeGit(): ?string
    {
        try {
            $process = new Process(['git', 'describe', '--tags', '--always'], base_path());
            $process->setTimeout(2);
            $process->run();

            $out = trim($process->getOutput());

            return $process->isSuccessful() && $out !== '' ? $out : null;
        } catch (Throwable) {
            return null;
        }
    }
}
