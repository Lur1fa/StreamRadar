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
    $types->skip('a', 'popout/web', ad: false);

    expect($types->active('a'))->toBe('frontpage/web');

    $this->travel(59)->minutes();
    expect($types->active('a'))->toBe('frontpage/web');

    $this->travel(2)->minutes();
    expect($types->active('a'))->toBe('popout/web');
});

test('skips are per channel', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web', ad: false);

    expect($types->active('b'))->toBe('popout/web');
});

test('site/web is never skipped', function () {
    $types = new PlayerTypes;
    foreach ($types->list() as $entry) {
        $types->skip('a', $entry, ad: true);
    }

    expect($types->active('a'))->toBe('site/web')
        ->and($types->inCascade('a'))->toBeTrue()
        ->and($types->inCascade('b'))->toBeFalse();
});

test('endCascade and clearAll remove skips', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web', ad: true);
    $types->skip('b', 'popout/web', ad: true);

    $types->endCascade('a');
    expect($types->active('a'))->toBe('popout/web')
        ->and($types->active('b'))->toBe('frontpage/web');

    foreach ($types->list() as $entry) {
        $types->skip('a', $entry, ad: true);
    }
    $types->endCascade('a');
    expect($types->inCascade('a'))->toBeFalse()
        ->and($types->active('a'))->toBe('popout/web');

    $types->clearAll();
    expect($types->active('b'))->toBe('popout/web');
});

test('only skips for ads start a cascade', function () {
    $types = new PlayerTypes;
    foreach (['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        $types->skip('a', $entry, ad: false);
    }
    expect($types->active('a'))->toBe('site/web')
        ->and($types->inCascade('a'))->toBeFalse();

    // A break reaching site/web with an ad skip among them is a cascade.
    $types->skip('b', 'popout/web', ad: true);
    foreach (['frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        $types->skip('b', $entry, ad: false);
    }
    expect($types->inCascade('b'))->toBeTrue();
});

test('the end of a cascade forgets only the skips for ads', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web', ad: false);
    $types->skip('a', 'frontpage/web', ad: true);
    $types->skip('a', 'popout/ios', ad: false);
    $types->skip('a', 'frontpage/ios', ad: true);
    expect($types->inCascade('a'))->toBeTrue();

    $types->endCascade('a');

    expect($types->inCascade('a'))->toBeFalse()
        ->and($types->active('a'))->toBe('frontpage/web');
    $types->skip('a', 'frontpage/web', ad: true);
    expect($types->active('a'))->toBe('frontpage/ios');

    // The failures keep their full hour.
    $this->travel(59)->minutes();
    expect($types->active('a'))->toBe('frontpage/ios');
    $this->travel(2)->minutes();
    expect($types->active('a'))->toBe('popout/web');
});

test('switchedAt records the last switch time', function () {
    $types = new PlayerTypes;
    expect($types->switchedAt('a'))->toBeNull();

    $this->travelTo(now()->startOfSecond());
    $types->skip('a', 'popout/web', ad: false);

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

test('a final fallback without ads keeps the channel until the break of the other types is over', function () {
    $types = app(PlayerTypes::class);
    $cascade = fn () => collect(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'])->each(fn (string $type) => $types->skip('a', $type, ad: true));

    $cascade();
    $types->finalAnswered('a', ad: false);
    expect($types->active('a'))->toBe('site/web');

    $this->travel(3)->minutes();
    $types->finalAnswered('a', ad: false);
    expect($types->active('a'))->toBe('popout/web');

    // It shows the break itself: the first playlist without ads is the end of it.
    $cascade();
    $types->finalAnswered('a', ad: true);
    expect($types->active('a'))->toBe('site/web');
    $types->finalAnswered('a', ad: false);
    expect($types->active('a'))->toBe('popout/web');
});
