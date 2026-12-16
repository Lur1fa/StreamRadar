<?php

use App\Services\Browse\StreamCardData;
use App\Services\Twitch\StreamMapper;

test('maps a card to the page shape with relayed images', function () {
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/category_streams_filtered.json')), true);
    $card = StreamMapper::toCard($fixture['data']['game']['streams']['edges'][0]['node']);

    $out = StreamCardData::from($card);

    expect($out)->toHaveKeys(['id', 'login', 'name', 'title', 'viewers', 'language', 'started_at', 'tags', 'is_mature', 'category', 'thumbnail_url', 'profile_image_url'])
        ->and($out['login'])->toBe('klupatwins')
        ->and($out['name'])->toBe('Klupatwins')
        ->and($out['viewers'])->toBe(573)
        ->and($out['language'])->toBe('de')
        ->and($out['category'])->toBe('Just Chatting')
        ->and($out['thumbnail_url'])->toStartWith('/relay/img/')
        ->and($out['thumbnail_url'])->toContain('{width}x{height}')
        ->and($out['profile_image_url'])->toStartWith('/relay/img/');
});

test('missing images become null', function () {
    $out = StreamCardData::from(['id' => '1', 'user_login' => 'a', 'user_name' => 'A', 'title' => 't', 'viewer_count' => 1, 'language' => 'en', 'thumbnail_url' => null, 'started_at' => null, 'tags' => [], 'is_mature' => false, 'game_name' => null, 'profile_image_url' => null]);

    expect($out['thumbnail_url'])->toBeNull()->and($out['profile_image_url'])->toBeNull()->and($out['category'])->toBeNull();
});
