<?php

use App\Services\Chat\RecentMessages;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Cache::flush());

test('parses message and notice events and skips the rest', function () {
    $body = file_get_contents(base_path('tests/Fixtures/chat/recent_messages.json'));
    Http::fake(['recent-messages.robotty.de/*' => Http::response($body)]);

    $events = app(RecentMessages::class)->for('testchan', 50);

    expect($events)->toHaveCount(2)
        ->and($events[0]['type'])->toBe('message')
        ->and($events[0]['channel'])->toBe('testchan')
        ->and($events[0]['text'])->toBe('hello there')
        ->and($events[1]['type'])->toBe('notice');

    Http::assertSent(fn ($r) => $r->url() === 'https://recent-messages.robotty.de/api/v2/recent-messages/testchan?limit=50'
        && $r->header('User-Agent')[0] === config('relay.user_agent'));
});

test('returns an empty list on a server error', function () {
    Http::fake(['recent-messages.robotty.de/*' => Http::response('boom', 500)]);

    expect(app(RecentMessages::class)->for('testchan'))->toBe([]);
});

test('results are cached briefly', function () {
    Http::fake(['recent-messages.robotty.de/*' => Http::response(['messages' => []])]);

    app(RecentMessages::class)->for('testchan');
    app(RecentMessages::class)->for('testchan');

    Http::assertSentCount(1);
});
