<?php

use App\Support\GitVersion;
use Illuminate\Support\Facades\Cache;

test('shared props carry app version and repository', function () {
    config(['app.version' => '1.4.0']);

    $this->get('/following')
        ->assertInertia(fn ($page) => $page
            ->where('app.version', '1.4.0')
            ->where('app.repository', 'https://github.com/Lur1fa/StreamRadar')
        );
});

test('version falls back when unset', function () {
    config(['app.version' => null]);

    $this->get('/following')
        ->assertInertia(fn ($page) => $page
            ->where('app.version', fn ($version) => is_string($version) && $version !== '')
        );
});

test('git is resolved at most once across requests', function () {
    config(['app.version' => null]);
    Cache::forget('app.version.git');

    $calls = 0;
    app()->instance(GitVersion::class, new class(function () use (&$calls) {
        $calls++;

        return 'v9.9.9-test';
    }) extends GitVersion
    {
        public function __construct(private Closure $fn) {}

        public function __invoke(): ?string
        {
            return ($this->fn)();
        }
    });

    foreach ([1, 2] as $_) {
        $this->get('/following')->assertInertia(fn ($page) => $page->where('app.version', 'v9.9.9-test'));
    }

    expect($calls)->toBe(1);
});
