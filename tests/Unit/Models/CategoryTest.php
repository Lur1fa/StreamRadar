<?php

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\Stream;

test('effectiveFilters returns local filters when use_global_filters is false', function () {
    $category = Category::factory()->withLocalFilters(200, ['pl', 'en'], ['gaming'])->create();

    $filters = $category->effectiveFilters();

    expect($filters['min_viewers'])->toBe(200)
        ->and($filters['languages'])->toBe(['pl', 'en'])
        ->and($filters['keywords'])->toBe(['gaming']);
});

test('effectiveFilters returns global settings when use_global_filters is true', function () {
    setAccountSetting('global_min_viewers', '100');
    setAccountSetting('global_languages', json_encode(['de']));
    setAccountSetting('global_keywords', json_encode(['esports']));

    $category = Category::factory()->create(['use_global_filters' => true]);
    $filters = $category->effectiveFilters();

    expect($filters['min_viewers'])->toBe(100)
        ->and($filters['languages'])->toBe(['de'])
        ->and($filters['keywords'])->toBe(['esports']);
});

test('effectiveFilters returns empty arrays when global settings are not configured', function () {
    $category = Category::factory()->create(['use_global_filters' => true]);
    $filters = $category->effectiveFilters();

    expect($filters['min_viewers'])->toBeNull()
        ->and($filters['languages'])->toBe([])
        ->and($filters['keywords'])->toBe([]);
});

test('getBoxArtUrlSized replaces width and height placeholders', function () {
    $category = Category::factory()->create([
        'box_art_url' => 'https://example.com/art-{width}x{height}.jpg',
    ]);

    expect($category->getBoxArtUrlSized(100, 200))->toBe('https://example.com/art-100x200.jpg');
});

test('getBoxArtUrlSized returns null when box_art_url is null', function () {
    $category = Category::factory()->create(['box_art_url' => null]);

    expect($category->getBoxArtUrlSized())->toBeNull();
});

test('getBoxArtUrlSized uses default dimensions', function () {
    $category = Category::factory()->create([
        'box_art_url' => 'https://example.com/{width}x{height}.jpg',
    ]);

    expect($category->getBoxArtUrlSized())->toBe('https://example.com/188x250.jpg');
});

test('has many streams', function () {
    $category = Category::factory()->create();
    Stream::factory()->count(3)->forCategory($category)->create();

    expect($category->streams)->toHaveCount(3);
});

test('has many alert rules', function () {
    $category = Category::factory()->create();
    AlertRule::factory()->count(2)->create(['category_id' => $category->id]);

    expect($category->alertRules)->toHaveCount(2);
});

test('an empty or missing filter source falls back to the legacy flag', function (?string $source, bool $useGlobal, string $expected) {
    $category = Category::factory()->make(['filter_source' => $source, 'use_global_filters' => $useGlobal]);

    expect($category->effectiveFilterSource())->toBe($expected);
})->with([
    'empty, global flag' => ['', true, 'global'],
    'empty, custom flag' => ['', false, 'custom'],
    'null, global flag' => [null, true, 'global'],
    'null, custom flag' => [null, false, 'custom'],
    'set source wins' => ['tag:speedrun', false, 'tag:speedrun'],
]);

test('effectiveFilters of an empty source uses the legacy flag', function () {
    setAccountSetting('global_min_viewers', '100');

    $custom = Category::factory()->withLocalFilters(250, ['en'], [])->make(['filter_source' => '', 'use_global_filters' => false]);
    $global = Category::factory()->withLocalFilters(250, ['en'], [])->make(['filter_source' => '', 'use_global_filters' => true]);

    expect($custom->effectiveFilters()['min_viewers'])->toBe(250)
        ->and($custom->effectiveFilters()['languages'])->toBe(['en'])
        ->and($global->effectiveFilters()['min_viewers'])->toBe(100);
});

test('box art is stored as a size template, also when given a sized URL', function () {
    $category = Category::factory()->create(['box_art_url' => 'https://static-cdn.jtvnw.net/ttv-boxart/33214-52x72.jpg']);

    expect($category->fresh()->getAttribute('box_art_url'))->toBe('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg')
        ->and($category->getBoxArtUrlSized(285, 380))->toBe('https://static-cdn.jtvnw.net/ttv-boxart/33214-285x380.jpg');
});
