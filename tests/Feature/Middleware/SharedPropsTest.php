<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\GitVersion;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/** Replaces `git describe` with a closure; returns a counter of the calls. */
function fakeGitVersion(Closure $describe): ArrayObject
{
    $calls = new ArrayObject(['count' => 0]);

    app()->instance(GitVersion::class, new class(function () use ($describe, $calls) {
        $calls['count']++;

        return $describe($calls['count']);
    }) extends GitVersion
    {
        public function __construct(private Closure $fn) {}

        public function __invoke(): ?string
        {
            return ($this->fn)();
        }
    });

    return $calls;
}

beforeEach(fn () => Cache::deleteMultiple(['app.version.git', 'app.version.git-failed']));

test('shared props carry app version and repository', function () {
    config(['app.version' => '1.4.0']);

    $this->get('/following')
        ->assertInertia(fn ($page) => $page
            ->where('app.version', '1.4.0')
            ->where('app.version_url', 'https://github.com/Lur1fa/StreamRadar/releases/tag/1.4.0')
            ->where('app.repository', 'https://github.com/Lur1fa/StreamRadar')
        );
});

test('the version links to its release or commit', function (string $version, ?string $url) {
    expect(HandleInertiaRequests::versionUrl($version))->toBe($url);
})->with([
    'release' => ['1.4.0', 'https://github.com/Lur1fa/StreamRadar/releases/tag/1.4.0'],
    'pre-release' => ['1.4.0-rc.1', 'https://github.com/Lur1fa/StreamRadar/releases/tag/1.4.0-rc.1'],
    'branch build' => ['main-f5e35b9', 'https://github.com/Lur1fa/StreamRadar/commit/f5e35b9'],
    'untagged build' => ['sha-f5e35b9', 'https://github.com/Lur1fa/StreamRadar/commit/f5e35b9'],
    'git describe' => ['1.3.0-4-gf5e35b9', 'https://github.com/Lur1fa/StreamRadar/commit/f5e35b9'],
    'bare hash' => ['f5e35b9', 'https://github.com/Lur1fa/StreamRadar/commit/f5e35b9'],
    'dev' => ['dev', null],
]);

test('version falls back when unset', function () {
    config(['app.version' => null]);

    $this->get('/following')
        ->assertInertia(fn ($page) => $page
            ->where('app.version', fn ($version) => is_string($version) && $version !== '')
        );
});

test('a configured APP_VERSION wins over a cached git version', function () {
    config(['app.version' => null]);
    fakeGitVersion(fn () => 'v9.9.9-test');
    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v9.9.9-test'));

    config(['app.version' => '2.0.0']);
    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', '2.0.0'));
});

test('git is resolved at most once across requests', function () {
    config(['app.version' => null]);
    $calls = fakeGitVersion(fn () => 'v9.9.9-test');

    foreach ([1, 2] as $_) {
        $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v9.9.9-test'));
    }

    expect($calls['count'])->toBe(1);
});

test('a git version is looked up again after an hour, so a checkout update shows', function () {
    config(['app.version' => null]);
    $calls = fakeGitVersion(fn (int $call) => $call === 1 ? 'v1.0.0' : 'v1.1.0');

    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v1.0.0'));

    $this->travel(59)->minutes();
    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v1.0.0'));

    $this->travel(2)->minutes();
    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v1.1.0'));

    expect($calls['count'])->toBe(2);
});

test('a failed git lookup shows dev without being cached for long', function () {
    config(['app.version' => null]);
    $calls = fakeGitVersion(fn (int $call) => $call === 1 ? null : 'v1.0.0');

    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'dev'));
    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'dev'));

    $this->travel(6)->minutes();
    $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v1.0.0'));

    expect($calls['count'])->toBe(2);
});

test('guests do not receive the app version', function () {
    config(['app.version' => '1.4.0']);
    Auth::logout();

    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Login')->missing('app'));
});
