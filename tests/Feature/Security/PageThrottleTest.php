<?php

use Illuminate\Support\Facades\Route;

// Each of these pages asks Twitch when it loads, like the JSON endpoints behind them.
test('pages that call Twitch carry the browse limiter', function (string $name) {
    expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:browse');
})->with(['category.show', 'channel.show', 'video.show', 'clip.show']);
