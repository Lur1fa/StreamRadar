<?php

use App\Services\Chat\ThirdPartyBadges;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function fakeUserBadges(): void
{
    $body = fn (string $name) => Http::response(file_get_contents(base_path("tests/Fixtures/chat/{$name}_badges.json")));
    Http::fake(['api.frankerfacez.com/*' => $body('ffz'), 'api.chatterino.com/*' => $body('chatterino')]);
}

beforeEach(fn () => Cache::flush());

test('FFZ badges are found by Twitch user id', function () {
    fakeUserBadges();

    $badges = app(ThirdPartyBadges::class)->for('1001');

    expect(array_column($badges, 'key'))->toBe(['ffz:2', 'ffz:3'])
        ->and($badges[1])->toMatchArray(['title' => 'FFZ Supporter', 'color' => '#755000'])
        ->and($badges[1]['url'])->toStartWith('/relay/img/')->toEndWith('cdn.frankerfacez.com/badge/3/2');
});

test('Chatterino badges are found by Twitch user id', function () {
    fakeUserBadges();
    $service = app(ThirdPartyBadges::class);

    expect(array_column($service->for('1003'), 'key'))->toBe(['chatterino:0', 'chatterino:1'])
        ->and($service->for('1003')[0]['url'])->toStartWith('/relay/img/')->toEndWith('fourtf.com/chatterino/badges/topd2x.png')
        ->and(array_column($service->for('1002'), 'key'))->toBe(['ffz:3', 'chatterino:1'])
        ->and($service->for('9999'))->toBe([])
        ->and($service->for(''))->toBe([]);
    Http::assertSentCount(2);
});

test('a failing provider gives no badges and is retried after five minutes', function () {
    Http::fake([
        'api.frankerfacez.com/*' => Http::response('x', 500),
        'api.chatterino.com/*' => Http::response(file_get_contents(base_path('tests/Fixtures/chat/chatterino_badges.json'))),
    ]);
    $service = app(ThirdPartyBadges::class);

    expect(array_column($service->for('1002'), 'key'))->toBe(['chatterino:1']);
    $this->travel(4)->minutes();
    $service->for('1002');
    Http::assertSentCount(2);
    $this->travel(2)->minutes();
    $service->for('1002');
    Http::assertSentCount(3);
});

test('malformed lists give no badges', function () {
    Http::fake([
        'api.frankerfacez.com/*' => Http::response(['badges' => [['id' => 3], 'x', ['id' => 4, 'urls' => ['2' => 5]]], 'users' => 'x']),
        'api.chatterino.com/*' => Http::response(['badges' => [['users' => ['1001']], ['image2' => 'https://elsewhere.example/x.png', 'users' => ['1001']]]]),
    ]);

    expect(app(ThirdPartyBadges::class)->for('1001'))->toBe([]);
});
