<?php

use App\Models\Setting;
use App\Services\Watch\PlayerTypes;
use Illuminate\Support\Facades\Cache;

beforeEach(fn () => Cache::flush());

test('the default list is used when nothing is saved', function () {
    expect((new PlayerTypes)->list())->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web']);
});

test('site/web is appended when the saved list lacks it', function () {
    Setting::set('twitch_player_types', 'popout/web');

    expect((new PlayerTypes)->list())->toBe(['popout/web', 'site/web']);
});

test('normalise trims, lower-cases and drops empty entries', function () {
    expect(PlayerTypes::normalise(' Popout/Web , frontpage/web,'))->toBe(['popout/web', 'frontpage/web'])
        ->and(PlayerTypes::normalise(null))->toBe(PlayerTypes::normalise(PlayerTypes::DEFAULT))
        ->and(PlayerTypes::normalise(' , '))->toHaveCount(5);
});

test('validEntry accepts type/platform pairs only', function () {
    expect(PlayerTypes::validEntry('popout/web'))->toBeTrue()
        ->and(PlayerTypes::validEntry('picture-by-picture/android'))->toBeTrue()
        ->and(PlayerTypes::validEntry('popout'))->toBeFalse()
        ->and(PlayerTypes::validEntry('popout/xbox'))->toBeFalse();
});

test('a skipped type is passed over for an hour', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web');

    expect($types->active('a'))->toBe('frontpage/web');

    $this->travel(59)->minutes();
    expect($types->active('a'))->toBe('frontpage/web');

    $this->travel(2)->minutes();
    expect($types->active('a'))->toBe('popout/web');
});

test('skips are per channel', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web');

    expect($types->active('b'))->toBe('popout/web');
});

test('site/web is never skipped', function () {
    $types = new PlayerTypes;
    foreach ($types->list() as $entry) {
        $types->skip('a', $entry);
    }

    expect($types->active('a'))->toBe('site/web')
        ->and($types->inCascade('a'))->toBeTrue()
        ->and($types->inCascade('b'))->toBeFalse();
});

test('clearChannel and clearAll remove skips', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web');
    $types->skip('b', 'popout/web');

    $types->clearChannel('a');
    expect($types->active('a'))->toBe('popout/web')
        ->and($types->active('b'))->toBe('frontpage/web');

    foreach ($types->list() as $entry) {
        $types->skip('a', $entry);
    }
    $types->clearChannel('a');
    expect($types->inCascade('a'))->toBeFalse();

    $types->clearAll();
    expect($types->active('b'))->toBe('popout/web');
});

test('switchedAt records the last switch time', function () {
    $types = new PlayerTypes;
    expect($types->switchedAt('a'))->toBeNull();

    $this->travelTo(now()->startOfSecond());
    $types->skip('a', 'popout/web');

    expect($types->switchedAt('a'))->toBe(now()->getTimestamp());
});

test('list drops malformed saved entries', function () {
    Setting::set('twitch_player_types', 'popout/web,popout,frontpage/xbox');

    expect((new PlayerTypes)->list())->toBe(['popout/web', 'site/web']);

    Setting::set('twitch_player_types', 'popout,frontpage/xbox');

    expect((new PlayerTypes)->list())->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web']);
});

test('split gives the player type and the platform', function () {
    expect(PlayerTypes::split('picture-by-picture/ios'))->toBe(['picture-by-picture', 'ios'])
        ->and(PlayerTypes::split('popout'))->toBe(['popout', '']);
});
