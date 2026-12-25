<?php

use App\Models\HistoryEvent;
use App\Services\Twitch\TwitchGqlService;

test('a query parameter of the wrong kind is ignored', function (string $uri) {
    $this->get($uri)->assertOk();
})->with([
    '/history?type[]=a', '/history?type=unknown', '/history?search[]=a',
    '/following/categories/all?search[]=a&min_viewers[]=1&languages[][]=en&sort[]=name',
]);

test('history filters by a known type', function () {
    HistoryEvent::factory()->create(['type' => HistoryEvent::STREAM_ONLINE]);
    HistoryEvent::factory()->create(['type' => HistoryEvent::STREAM_OFFLINE]);

    $this->get('/history?type=stream_offline')->assertInertia(fn ($page) => $page->has('events.data', 1)->where('filters.type', 'stream_offline'));
    $this->get('/history?type=nonsense')->assertInertia(fn ($page) => $page->has('events.data', 2)->where('filters.type', null));
});

test('loading more without a place to start from is refused', function (string $uri) {
    $this->getJson($uri)->assertStatus(422)->assertJsonValidationErrors('cursor');
})->with(['/browse/more', '/category/chess/more', '/category/chess/clips', '/search/more?section=channels&q=a', '/channel/someone/videos', '/channel/someone/clips', '/following/videos/more', '/following/clips/more']);

test('a tag longer than Twitch allows is left out', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('topStreams')->with(['de'], [])->andReturn([]);

    $this->get('/browse?tab=live&languages[]=DE&languages[]=xx&tag='.str_repeat('a', 51))
        ->assertInertia(fn ($page) => $page->where('filters', ['languages' => ['de'], 'tag' => null]));
});

test('alerts and blocked open the tab in the address', function (string $uri, string $tab) {
    $this->get($uri)->assertInertia(fn ($page) => $page->where('tab', $tab));
})->with([
    ['/alerts', 'rules'],
    ['/alerts?tab=presets', 'presets'],
    ['/alerts?tab[]=x', 'rules'],
    ['/blacklist', 'channels'],
    ['/blacklist?tab=tags', 'tags'],
    ['/blacklist?tab=nonsense', 'channels'],
]);
