<?php

use App\Services\Chat\SevenTvCosmetics;
use Illuminate\Support\Facades\Cache;

function sevenTvEvents(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/7tv/events.json')), true);
}

beforeEach(function () {
    Cache::flush();
    $this->cosmetics = app(SevenTvCosmetics::class);
    foreach (sevenTvEvents() as $event) {
        $this->cosmetics->handle($event);
    }
});

test('an entitlement gives the user a badge and a paint', function () {
    $user = $this->cosmetics->forUser('2002');

    expect($user['paint'])->toBe('01LINEAR')
        ->and($user['badge'])->toMatchArray(['key' => '7tv:01BADGE', 'title' => 'Test Badge'])
        ->and($user['badge']['url'])->toStartWith('/relay/img/')->toEndWith('cdn.7tv.app/badge/01BADGE/2x.webp')
        ->and($this->cosmetics->forUser('1'))->toBe(['badge' => null, 'paint' => null, 'emote_set' => null])
        ->and($this->cosmetics->forUser(''))->toBe(['badge' => null, 'paint' => null, 'emote_set' => null]);
});

test('another process reads the same cosmetics from the cache', function () {
    app()->forgetInstance(SevenTvCosmetics::class);
    $web = app(SevenTvCosmetics::class);
    $web->preload(['2002', '1', '']);

    expect($web->forUser('2002')['paint'])->toBe('01LINEAR')
        ->and($web->forUser('1')['paint'])->toBeNull();
});

test('paint definitions are converted with colors as hex', function () {
    $paints = $this->cosmetics->paints(['01LINEAR', '01IMAGE', 'unknown']);

    expect(array_keys($paints))->toBe(['01LINEAR', '01IMAGE'])
        ->and($paints['01LINEAR'])->toMatchArray([
            'function' => 'LINEAR_GRADIENT', 'angle' => 90, 'repeat' => false, 'image' => null, 'color' => null,
            'stops' => [['at' => 0.0, 'color' => '#ffffffff'], ['at' => 0.3333, 'color' => '#00bfffff'], ['at' => 1.0, 'color' => '#9146ffff']],
        ])
        ->and($paints['01LINEAR']['shadows'][0])->toBe(['x' => 0.0, 'y' => 1.0, 'radius' => 4.0, 'color' => '#0084ffff'])
        ->and($paints['01IMAGE']['image'])->toStartWith('/relay/img/');
});

test('a removed entitlement is taken away, another one is not', function () {
    $remove = fn (string $kind, string $ref) => $this->cosmetics->handle(['type' => 'entitlement.delete', 'body' => ['object' => [
        'kind' => $kind, 'ref_id' => $ref, 'user' => ['connections' => [['id' => '2002', 'platform' => 'TWITCH']]],
    ]]]);

    $remove('PAINT', '01OTHER');
    expect($this->cosmetics->forUser('2002')['paint'])->toBe('01LINEAR');
    $remove('PAINT', '01LINEAR');
    expect($this->cosmetics->forUser('2002')['paint'])->toBeNull()
        ->and($this->cosmetics->forUser('2002')['badge'])->not->toBeNull();
});

test('malformed events are ignored', function (array $event) {
    $this->cosmetics->handle($event);
    expect($this->cosmetics->forUser('2002')['paint'])->toBe('01LINEAR');
})->with([
    [[]],
    [['type' => 'cosmetic.create', 'body' => ['object' => 'x']]],
    [['type' => 'cosmetic.create', 'body' => ['object' => ['kind' => 'PAINT', 'data' => ['id' => '01LINEAR', 'function' => 'CONIC', 'stops' => 'x']]]]],
    [['type' => 'cosmetic.create', 'body' => ['object' => ['kind' => 'BADGE', 'data' => ['id' => '01X', 'host' => ['url' => '//evil.example/x']]]]]],
    [['type' => 'entitlement.create', 'body' => ['object' => ['kind' => 'PAINT', 'ref_id' => ['x'], 'user' => ['connections' => 'x']]]]],
]);

test('a personal emote set follows its updates', function () {
    $names = fn () => array_column($this->cosmetics->emoteSets(['01SET', 'unknown'])['01SET'], 'name');
    $update = fn (array $changes) => $this->cosmetics->handle(['type' => 'emote_set.update', 'body' => ['id' => '01SET', ...$changes]]);

    expect($this->cosmetics->forUser('2002')['emote_set'])->toBe('01SET')
        ->and($names())->toBe(['MyCat', 'MyRain']);

    $update(['updated' => [['key' => 'emotes', 'old_value' => ['id' => '01E1', 'name' => 'MyCat'], 'value' => ['id' => '01E1', 'name' => 'Cat2']]]]);
    expect($names())->toBe(['MyRain', 'Cat2']);

    $update(['pulled' => [['key' => 'emotes', 'old_value' => ['id' => '01E1', 'name' => 'Cat2']], ['key' => 'emotes', 'old_value' => ['id' => '01E2', 'name' => 'MyRain']]]]);
    expect($names())->toBe([])
        ->and($this->cosmetics->forUser('2002')['emote_set'])->toBeNull();
});

test('sets that are not personal are left out', function () {
    $this->cosmetics->handle(['type' => 'emote_set.create', 'body' => ['object' => ['id' => '01CHANNEL', 'flags' => 0]]]);
    $this->cosmetics->handle(['type' => 'emote_set.update', 'body' => ['id' => '01CHANNEL', 'pushed' => [['key' => 'emotes', 'value' => ['id' => '01E1', 'name' => 'X']]]]]);

    expect($this->cosmetics->emoteSets(['01CHANNEL']))->toBe([]);
});

test('gains are announced once, losses are not', function () {
    $gains = [];
    $this->cosmetics->onGain(function (string $id) use (&$gains) {
        $gains[] = [$id, $this->cosmetics->forUser($id)['paint']];
    });
    $event = fn (string $type, string $ref) => $this->cosmetics->handle(['type' => $type, 'body' => ['object' => [
        'kind' => 'PAINT', 'ref_id' => $ref, 'user' => ['connections' => [['id' => '3003', 'platform' => 'TWITCH']]],
    ]]]);

    $event('entitlement.create', '01LINEAR');
    $event('entitlement.create', '01LINEAR');
    $event('entitlement.delete', '01LINEAR');
    $event('entitlement.create', '01IMAGE');

    expect($gains)->toBe([['3003', '01LINEAR'], ['3003', '01IMAGE']]);
});
