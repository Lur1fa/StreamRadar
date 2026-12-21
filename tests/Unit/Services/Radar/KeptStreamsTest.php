<?php

use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\Radar\KeptStreams;

test('counts by category match kept streams', function () {
    $a = Category::factory()->create();
    $b = Category::factory()->create();
    Stream::factory()->forCategory($a)->count(2)->create();
    Stream::factory()->forCategory($a)->create(['missing_since' => now()]);
    Stream::factory()->forCategory($b)->create();

    expect(KeptStreams::countsByCategory(testOwner()))->toBe([$a->id => 2, $b->id => 1]);
});

test('counts leave out paused categories and offline thumbnails', function () {
    $active = Category::factory()->create();
    $paused = Category::factory()->inactive()->create();
    Stream::factory()->forCategory($active)->create();
    Stream::factory()->forCategory($paused)->create();

    expect(KeptStreams::countsByCategory(testOwner()))->toBe([$active->id => 1]);
});

test('the query adds followed channels outside any category', function () {
    $cat = Category::factory()->create();
    Stream::factory()->forCategory($cat)->create(['user_login' => 'incat']);
    Stream::factory()->forCategory(Category::factory()->inactive()->create())->create(['user_login' => 'viachannel']);
    Stream::factory()->forCategory(Category::factory()->inactive()->create())->create(['user_login' => 'nobody']);
    TrackedChannel::factory()->create(['user_login' => 'viachannel']);

    $logins = KeptStreams::query(testOwner())->pluck('user_login')->all();

    expect($logins)->toContain('incat', 'viachannel')->not->toContain('nobody');
});
