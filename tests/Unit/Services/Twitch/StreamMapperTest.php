<?php

use App\Services\Twitch\StreamMapper;
use App\Support\Twitch;

test('maps a GraphQL stream node to the Helix shape the sync reads', function () {
    $node = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/category_streams.json')), true)['data']['game']['streams']['edges'][0]['node'];
    $s = StreamMapper::toHelix($node);
    expect(array_keys($s))->toEqualCanonicalizing(['id', 'user_id', 'user_login', 'user_name', 'game_id', 'game_name', 'title', 'viewer_count', 'language', 'thumbnail_url', 'started_at', 'tags', 'is_mature'])
        ->and($s['language'])->toBe(strtolower($node['language']))
        ->and($s['thumbnail_url'])->toContain('{width}x{height}')
        ->and($s['viewer_count'])->toBe($node['viewersCount'])
        ->and($s['user_login'])->toBe($node['broadcaster']['login'])
        ->and($s['is_mature'])->toBeBool()
        ->and($s['tags'])->each->toBeString();
});

test('a stream without a game maps game fields to null', function () {
    $s = StreamMapper::toHelix([
        'id' => '1', 'title' => 't', 'viewersCount' => 3, 'language' => 'EN', 'createdAt' => '2026-01-01T00:00:00Z',
        'previewImageURL' => null, 'freeformTags' => [], 'game' => null,
        'broadcaster' => ['id' => '9', 'login' => 'a', 'displayName' => 'A', 'broadcastSettings' => ['isMature' => true]],
    ]);
    expect($s['game_id'])->toBeNull()->and($s['game_name'])->toBeNull()
        ->and($s['thumbnail_url'])->toBeNull()->and($s['is_mature'])->toBeTrue();
});

test('templateFromSized handles sized, templated and plain URLs', function () {
    expect(Twitch::templateFromSized('https://x/a-440x248.jpg'))->toBe('https://x/a-{width}x{height}.jpg')
        ->and(Twitch::templateFromSized('https://x/a-{width}x{height}.jpg'))->toBe('https://x/a-{width}x{height}.jpg')
        ->and(Twitch::templateFromSized('https://x/a.png'))->toBe('https://x/a.png')
        ->and(Twitch::templateFromSized(null))->toBeNull();
});

test('toCard adds the broadcaster avatar to the Helix shape', function () {
    $node = ['id' => '1', 'broadcaster' => ['id' => '2', 'login' => 'a', 'profileImageURL' => 'https://x/y.png']];

    expect(StreamMapper::toCard($node))->toMatchArray(['id' => '1', 'user_login' => 'a', 'profile_image_url' => 'https://x/y.png'])
        ->and(StreamMapper::toCard(['id' => '1'])['profile_image_url'])->toBeNull();
});
