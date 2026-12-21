<?php

use App\Services\Chat\SevenTvCosmetics;
use App\Services\Chat\SevenTvFeed;
use React\EventLoop\LoopInterface;

/** A feed whose loop never runs, so nothing connects. */
function sevenTvFeed(): SevenTvFeed
{
    $loop = Mockery::mock(LoopInterface::class)->shouldIgnoreMissing();
    $feed = app(SevenTvFeed::class);
    $feed->start($loop, fn () => null);
    (fn () => $this->connecting = true)->call($feed);

    return $feed;
}

test('channels are subscribed once and unsubscribed when no longer wanted', function () {
    $feed = sevenTvFeed();
    $feed->want(['1000', '2000']);
    $frames = array_map(fn ($f) => json_decode($f, true), $feed->plan());

    expect(array_map(fn ($f) => [$f['op'], $f['d']['type'], $f['d']['condition']['id']], $frames))->toBe([
        [35, 'entitlement.*', '1000'], [35, 'cosmetic.*', '1000'], [35, 'emote_set.*', '1000'],
        [35, 'entitlement.*', '2000'], [35, 'cosmetic.*', '2000'], [35, 'emote_set.*', '2000'],
    ])
        ->and($frames[0]['d']['condition'])->toBe(['ctx' => 'channel', 'platform' => 'TWITCH', 'id' => '1000'])
        ->and($feed->plan())->toBe([]);

    $feed->want(['2000']);
    expect(array_map(fn ($f) => json_decode($f, true)['op'], $feed->plan()))->toBe([36, 36, 36]);
});

test('events reach the cosmetics', function () {
    $feed = sevenTvFeed();
    foreach (json_decode(file_get_contents(base_path('tests/Fixtures/7tv/events.json')), true) as $event) {
        expect($feed->receive(json_encode(['op' => 0, 'd' => $event])))->toBeTrue();
    }

    expect(app(SevenTvCosmetics::class)->forUser('2002')['paint'])->toBe('01LINEAR');
});

test('a reconnect request ends the connection and junk does not', function () {
    $feed = sevenTvFeed();

    expect($feed->receive('{"op":4,"d":{}}'))->toBeFalse()
        ->and($feed->receive('not json'))->toBeTrue()
        ->and($feed->receive('{"d":{}}'))->toBeTrue();
});

test('silence for three heartbeats is stale', function () {
    $feed = sevenTvFeed();
    $feed->receive('{"op":1,"d":{"heartbeat_interval":10000}}');

    expect($feed->stale(microtime(true) + 20))->toBeFalse()
        ->and($feed->stale(microtime(true) + 31))->toBeTrue();
});

test('the delay grows to a minute', function () {
    $feed = sevenTvFeed();

    expect(array_map(fn () => $feed->nextDelay(1000.0), range(1, 8)))->toBe([1, 2, 4, 8, 16, 32, 60, 60]);
});
