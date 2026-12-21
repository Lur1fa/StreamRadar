<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\HistoryEvent;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\Relay\ImageRelay;
use App\Support\Twitch;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->actingAs(adminUser());
    $cdn = 'https://static-cdn.jtvnw.net/';

    $category = Category::factory()->create(['box_art_url' => $cdn.'ttv-boxart/1-{width}x{height}.jpg']);
    Stream::factory()->forCategory($category)->create([
        'thumbnail_url' => $cdn.'previews-ttv/live_user_a-{width}x{height}.jpg',
        'profile_image_url' => $cdn.'jtv_user_pictures/a.png',
        'game_box_art_url' => $cdn.'ttv-boxart/1-{width}x{height}.jpg',
    ]);
    TrackedChannel::factory()->create(['profile_image_url' => $cdn.'jtv_user_pictures/b.png']);
    BlacklistRule::factory()->create(['profile_image_url' => $cdn.'jtv_user_pictures/c.png']);
    HistoryEvent::factory()->create(['profile_image_url' => $cdn.'jtv_user_pictures/d.png']);
});

test('no Inertia page ships a third-party image URL', function (string $path) {
    $version = app(HandleInertiaRequests::class)->version(request());

    $response = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])->get($path);

    $response->assertOk();
    $props = $response->json('props');
    expect($props)->toBeArray();
    assertNoThirdPartyImageUrls($props);
})->with(['/following', '/following/channels', '/following/categories', '/following/categories/all', '/blacklist', '/history', '/alerts', '/settings']);

test('a followed category\'s matches ship relayed images only', function (bool $twitchUp) {
    $cdn = 'https://static-cdn.jtvnw.net/';
    Http::fake(['gql.twitch.tv/*' => $twitchUp
        ? Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/category_by_slug.json')), true))
        : Http::response('', 500)]);
    $category = Category::factory()->create([
        'twitch_id' => '509658',
        'name' => 'Just Chatting',
        'box_art_url' => $cdn.'ttv-boxart/509658-{width}x{height}.jpg',
    ]);
    Stream::factory()->forCategory($category)->create([
        'thumbnail_url' => $cdn.'previews-ttv/live_user_e-{width}x{height}.jpg',
        'profile_image_url' => $cdn.'jtv_user_pictures/e.png',
        'game_box_art_url' => $cdn.'ttv-boxart/509658-{width}x{height}.jpg',
    ]);
    $version = app(HandleInertiaRequests::class)->version(request());

    $response = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
        ->get('/category/just-chatting?name='.urlencode('Just Chatting').'&view=matches');

    $response->assertOk();
    expect($response->json('props.view'))->toBe('matches')
        ->and($response->json('props.matches.items'))->toHaveCount(1)
        ->and($response->json('props.category.box_art_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->json('props'));
})->with(['Twitch answering' => true, 'Twitch down' => false]);

test('the relay trait output is a relay URL for relayed attributes only', function () {
    $category = Category::first();

    expect($category->toArray()['box_art_url'])->toStartWith('/relay/img/')
        ->and($category->box_art_url)->toStartWith('https://static-cdn.jtvnw.net/')
        ->and($category->only(['box_art_url'])['box_art_url'])->toStartWith('https://static-cdn.jtvnw.net/');
});

test('category search results are relayed', function () {
    $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/search_categories.json')), true);
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);

    $response = $this->getJson('/tracking/search?query=fort');

    $response->assertOk();
    expect($response->json())->not->toBeEmpty();
    assertNoThirdPartyImageUrls($response->json());
    expect($response->json('0.box_art_url'))->toStartWith('/relay/img/');
});

test('a relayed box art URL is stored as the raw Twitch URL', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => []])]);
    $raw = 'https://static-cdn.jtvnw.net/ttv-boxart/999-{width}x{height}.jpg';
    $relayed = app(ImageRelay::class)->url($raw);

    $this->post('/tracking/categories', ['twitch_id' => '999', 'name' => 'Relay Test', 'box_art_url' => $relayed]);

    expect(Category::where('twitch_id', '999')->first()->box_art_url)->toBe($raw);
});

test('an unsigned box art URL falls back to the standard template', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => []])]);

    $this->post('/tracking/categories', ['twitch_id' => '998', 'name' => 'Forged', 'box_art_url' => '/relay/img/AAAAAAAAAAAAAAAAAAAAAA/static-cdn.jtvnw.net/x.jpg']);

    expect(Category::where('twitch_id', '998')->first()->box_art_url)->toBe(Twitch::boxArtTemplate('998'));
});

test('the export keeps raw Twitch image URLs', function () {
    $response = $this->get('/settings/export');

    $response->assertOk();
    expect($response->getContent())->toContain('static-cdn.jtvnw.net')->not->toContain('/relay/img/');
});
