<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    // Without a user /login redirects to the setup page.
    User::factory()->admin()->create();
});

it('sends the CSP header with a nonce matching the inline theme script', function () {
    $response = $this->get('/login');

    $csp = $response->headers->get('Content-Security-Policy');
    expect($csp)->not->toBeNull();

    preg_match("/script-src 'self' 'nonce-([^']+)'/", $csp, $header);
    preg_match('/<script nonce="([^"]+)">/', $response->getContent(), $inline);

    expect($header[1] ?? null)->not->toBeEmpty()
        ->and($inline[1] ?? null)->toBe($header[1]);

    expect($csp)->toContain("media-src 'self' blob: data:;")
        ->toContain("default-src 'self'")
        ->toContain("connect-src 'self' ws://localhost:8080 wss://localhost:8080")
        ->toContain("worker-src 'self' blob:")
        ->toContain("frame-ancestors 'none'");
});

it('includes the request port in the websocket sources', function () {
    $csp = $this->get('http://example.test:8127/login')->headers->get('Content-Security-Policy');

    expect($csp)->toContain('ws://example.test:8127 wss://example.test:8127');
});

it('does not reference external font or flag hosts', function () {
    $html = $this->get('/login')->getContent();

    expect($html)->not->toContain('fonts.bunny.net')
        ->and($html)->not->toContain('flagcdn.com');
});

it('skips the header while Vite runs hot', function () {
    $hot = tempnam(sys_get_temp_dir(), 'hot');
    Vite::useHotFile($hot);

    try {
        $this->get('/login')->assertHeaderMissing('Content-Security-Policy');
    } finally {
        unlink($hot);
    }
});

it('sends the CSP header on error pages rendered by the exception handler', function (string $path, int $status) {
    Route::middleware('web')->group(function () {
        Route::get('/test-expired', fn () => abort(419));
        Route::get('/test-broken', fn () => throw new RuntimeException('boom'));
    });

    $response = $this->get($path);

    $response->assertStatus($status);
    expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'self'")->toContain("frame-ancestors 'none'");
})->with([
    'unknown url' => ['/no/such/page', 404],
    'page expired' => ['/test-expired', 419],
    'server error' => ['/test-broken', 500],
]);
