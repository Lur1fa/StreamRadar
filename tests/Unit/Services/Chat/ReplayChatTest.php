<?php

use App\Services\Chat\ReplayChat;
use App\Services\Chat\SevenTvCosmetics;
use App\Services\Relay\ImageRelay;
use App\Services\Relay\RelaySigner;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    $this->images = new class(app(RelaySigner::class)) extends ImageRelay
    {
        public function url(?string $url): ?string
        {
            return $url === null ? null : '/relay/test?u='.$url;
        }
    };
});

function replayComment(string $id, int $offset, array $fragments, string $login = 'viewer'): array
{
    return ['id' => $id, 'offset' => $offset, 'user_id' => '1001', 'login' => $login, 'name' => ucfirst($login), 'color' => '#FF0000',
        'badges' => [['set' => 'subscriber', 'version' => '3']], 'fragments' => $fragments];
}

test('maps fragments to text and emote ranges', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->once()->with('99', 60)->andReturn([
        replayComment('a', 61, [
            ['text' => 'hello ', 'emote_id' => null],
            ['text' => 'Kappa', 'emote_id' => '25'],
            ['text' => ' and ', 'emote_id' => null],
            ['text' => 'Keepo', 'emote_id' => '1902'],
        ]),
    ]);

    $m = (new ReplayChat($gql, $this->images, userBadges(['1001' => [['key' => 'ffz:3', 'title' => 'FFZ Supporter', 'url' => '/relay/x']]]), app(SevenTvCosmetics::class)))->at('99', 60)[0];

    expect($m)->toMatchArray([
        'id' => 'a', 'login' => 'viewer', 'name' => 'Viewer', 'color' => '#FF0000', 'text' => 'hello Kappa and Keepo',
        'action' => false, 'reply' => null, 'ts' => 0, 'offset' => 61,
        'badges' => [['set' => 'subscriber', 'version' => '3']], 'user_id' => '1001',
        'extra_badges' => [['key' => 'ffz:3', 'title' => 'FFZ Supporter', 'url' => '/relay/x']],
    ]);
    expect(array_map(fn ($e) => [$e['id'], $e['start'], $e['end']], $m['emotes']))->toBe([['25', 6, 10], ['1902', 16, 20]])
        ->and($m['emotes'][0]['url'])->toBe('/relay/test?u=https://static-cdn.jtvnw.net/emoticons/v2/25/default/dark/1.0')
        ->and($m['emotes'][0]['url2'])->toBe('/relay/test?u=https://static-cdn.jtvnw.net/emoticons/v2/25/default/dark/2.0');
});

test('emote ranges count code points, not bytes or UTF-16 units', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->andReturn([
        replayComment('a', 1, [['text' => '😀é ', 'emote_id' => null], ['text' => 'LUL', 'emote_id' => '425618']]),
    ]);

    $m = (new ReplayChat($gql, $this->images, userBadges(), app(SevenTvCosmetics::class)))->at('99', 0)[0];

    expect($m['text'])->toBe('😀é LUL')
        ->and([$m['emotes'][0]['start'], $m['emotes'][0]['end']])->toBe([3, 5]);
});

test('sorts by offset then id and keeps empty login and name of a deleted commenter', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->andReturn([
        replayComment('b', 5, [['text' => 'x', 'emote_id' => null]]),
        replayComment('z', 4, [['text' => 'x', 'emote_id' => null]]),
        replayComment('a', 5, [['text' => 'x', 'emote_id' => null]], ''),
    ]);

    $out = (new ReplayChat($gql, $this->images, userBadges(), app(SevenTvCosmetics::class)))->at('99', 0);

    expect(array_column($out, 'id'))->toBe(['z', 'a', 'b'])
        ->and([$out[1]['login'], $out[1]['name']])->toBe(['', '']);
});

test('uses the exact offset for the upstream call and the cache key', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->once()->with('99', 95)->andReturn([replayComment('a', 95, [['text' => 'x', 'emote_id' => null]])]);
    $gql->shouldReceive('videoComments')->once()->with('99', 100)->andReturn([]);
    $replay = new ReplayChat($gql, $this->images, userBadges(), app(SevenTvCosmetics::class));

    expect($replay->at('99', 95))->toHaveCount(1);
    expect($replay->at('99', 95))->toHaveCount(1); // cached
    expect($replay->at('99', 100))->toBe([]);
});

test('asks again soon for a window without a later message', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->with('99', 95)->times(3)->andReturn(
        [replayComment('a', 95, [['text' => 'x', 'emote_id' => null]])],
        [replayComment('a', 95, [['text' => 'x', 'emote_id' => null]]), replayComment('b', 96, [['text' => 'x', 'emote_id' => null]])],
        [],
    );
    $replay = new ReplayChat($gql, $this->images, userBadges(), app(SevenTvCosmetics::class));

    expect($replay->at('99', 95))->toHaveCount(1);
    $this->travel(5)->seconds();
    expect($replay->at('99', 95))->toHaveCount(2);
    $this->travel(200)->seconds();
    expect($replay->at('99', 95))->toHaveCount(2);
    $this->travel(200)->seconds();
    expect($replay->at('99', 95))->toBe([]);
});

test('does not cache failures', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->twice()->andThrow(new TwitchUnavailable('x'), new TwitchUnavailable('x'));
    $replay = new ReplayChat($gql, $this->images, userBadges(), app(SevenTvCosmetics::class));

    foreach ([1, 2] as $_) {
        expect(fn () => $replay->at('99', 0))->toThrow(TwitchUnavailable::class);
    }
});

test('two offsets in the same 30 second bucket make two upstream calls', function () {
    $gql = Mockery::mock(TwitchGqlService::class);
    $gql->shouldReceive('videoComments')->once()->with('99', 61)->andReturn([]);
    $gql->shouldReceive('videoComments')->once()->with('99', 74)->andReturn([]);
    $replay = new ReplayChat($gql, $this->images, userBadges(), app(SevenTvCosmetics::class));

    $replay->at('99', 61);
    $replay->at('99', 74);
});
