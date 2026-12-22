<?php

use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\Radar\KeptStreams;

test('counts by category match kept streams and sum their viewers', function () {
    $a = Category::factory()->create();
    $b = Category::factory()->create();
    Stream::factory()->forCategory($a)->withViewers(100)->create();
    Stream::factory()->forCategory($a)->withViewers(250)->create();
    Stream::factory()->forCategory($a)->withViewers(9000)->create(['missing_since' => now()]);
    Stream::factory()->forCategory($b)->withViewers(7)->create();

    expect(KeptStreams::countsByCategory(testOwner()))->toBe([
        $a->id => ['count' => 2, 'viewers' => 350],
        $b->id => ['count' => 1, 'viewers' => 7],
    ]);
});

test('counts leave out paused categories and offline thumbnails', function () {
    $active = Category::factory()->create();
    $paused = Category::factory()->inactive()->create();
    Stream::factory()->forCategory($active)->create();
    Stream::factory()->forCategory($paused)->create();

    expect(KeptStreams::countsByCategory(testOwner()))->toHaveKeys([$active->id])->toHaveCount(1);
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

test('prune drops kept streams the current filters no longer let through', function () {
    setAccountSetting('global_languages', json_encode(['en', 'de']));
    setAccountSetting('global_min_viewers', '1');
    $global = Category::factory()->create(['filter_source' => 'global', 'use_global_filters' => true]);

    Stream::factory()->forCategory($global)->create(['user_login' => 'english', 'language' => 'en', 'viewer_count' => 5]);
    Stream::factory()->forCategory($global)->create(['user_login' => 'russian', 'language' => 'ru', 'viewer_count' => 50]);
    Stream::factory()->forCategory($global)->create(['user_login' => 'empty', 'language' => 'de', 'viewer_count' => 0]);
    Stream::factory()->forCategory($global)->create(['user_login' => 'followed', 'language' => 'ja', 'viewer_count' => 0]);
    TrackedChannel::factory()->create(['user_login' => 'followed']);

    expect(KeptStreams::prune(testOwner()))->toBe(2)
        ->and(Stream::pluck('user_login')->sort()->values()->all())->toBe(['english', 'followed']);
});

test('prune follows a category\'s custom filters and pauses', function () {
    $custom = Category::factory()->create(['filter_source' => 'custom', 'use_global_filters' => false, 'keywords' => ['speedrun']]);
    $paused = Category::factory()->inactive()->create();

    Stream::factory()->forCategory($custom)->create(['user_login' => 'runner', 'title' => 'Any% Speedrun']);
    Stream::factory()->forCategory($custom)->create(['user_login' => 'casual', 'title' => 'Chill stream']);
    Stream::factory()->forCategory($paused)->create(['user_login' => 'pausedcat']);

    KeptStreams::prune(testOwner());

    expect(Stream::pluck('user_login')->all())->toBe(['runner']);
});

test('prune drops blocked streams whatever their capitals, also of a followed channel', function () {
    $category = Category::factory()->create(['filter_source' => 'custom', 'use_global_filters' => false]);
    Stream::factory()->forCategory($category)->create(['user_login' => 'tagged', 'tags' => ['English']]);
    Stream::factory()->forCategory($category)->create(['user_login' => 'other', 'tags' => ['Deutsch']]);
    Stream::factory()->create(['user_login' => 'followed', 'category_id' => null, 'tags' => ['ENGLISH']]);
    TrackedChannel::factory()->create(['user_login' => 'followed']);
    BlacklistRule::factory()->create(['type' => 'tag', 'value' => 'english']);

    KeptStreams::prune(testOwner());

    expect(Stream::pluck('user_login')->all())->toBe(['other']);
});

test('search finds a tag whatever its capitals', function () {
    $category = Category::factory()->create();
    Stream::factory()->forCategory($category)->create(['user_login' => 'tagged', 'tags' => ['English']]);
    Stream::factory()->forCategory($category)->create(['user_login' => 'other', 'tags' => null]);

    expect(KeptStreams::query(testOwner(), ['search' => 'english'])->pluck('user_login')->all())->toBe(['tagged']);
});

test('"_" in a search means itself', function () {
    foreach (['a_c', 'abc'] as $login) {
        Stream::factory()->forCategory(Category::factory()->create())->create(['user_login' => $login, 'user_name' => strtoupper($login), 'title' => 'x', 'tags' => []]);
    }

    expect(KeptStreams::query(testOwner(), ['search' => 'a_c'])->pluck('user_login')->all())->toBe(['a_c']);
});
