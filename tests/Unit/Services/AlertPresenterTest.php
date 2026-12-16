<?php

use App\Models\AlertRule;
use App\Models\Stream;
use App\Services\AlertTemplateRenderer;
use App\Services\Notifications\AlertPresenter;

test('rules with the same template are grouped per stream, different templates stay apart', function () {
    $stream = new Stream(['twitch_id' => '1', 'user_login' => 'a', 'user_name' => 'A']);
    $template = ['version' => 1, 'blocks' => [['type' => 'field', 'field' => 'title']]];

    $groups = AlertPresenter::group([
        ['rule' => new AlertRule(['name' => 'One']), 'stream' => $stream],
        ['rule' => new AlertRule(['name' => 'Two']), 'stream' => $stream],
        ['rule' => new AlertRule(['name' => 'Three', 'notification_template' => $template]), 'stream' => $stream],
    ]);

    expect($groups)->toHaveCount(2)
        ->and($groups[0]['rules'])->toBe(['One', 'Two'])
        ->and($groups[1]['rules'])->toBe(['Three'])
        ->and($groups[1]['template'])->toBe($template);
});

test('details are the same for every channel and only link valid Twitch logins', function () {
    $stream = new Stream([
        'user_login' => 'shroud', 'user_name' => 'shroud', 'viewer_count' => 42831, 'language' => 'en',
        'game_name' => 'VALORANT', 'game_box_art_url' => 'https://static-cdn.jtvnw.net/ttv-boxart/1_IGDB-{width}x{height}.jpg',
        'profile_image_url' => 'https://evil.example.com/a.png',
    ]);

    $details = AlertPresenter::details($stream, 36, 48);

    expect($details)
        ->url->toBe('https://www.twitch.tv/shroud')
        ->viewers->toBe('42,831')
        ->category->toBe('VALORANT')
        ->language->toBe('EN')
        ->avatar->toBeNull()
        ->category_box_art->toBe('https://static-cdn.jtvnw.net/ttv-boxart/1_IGDB-36x48.jpg')
        ->and(AlertPresenter::headline($stream))->toBe('shroud is live')
        ->and(AlertPresenter::url(new Stream(['user_login' => '../admin'])))->toBe('https://www.twitch.tv/');
});

test('the default click link is the in-app channel page when the app url is public', function () {
    config(['app.url' => 'https://radar.example.com/']);
    $stream = new Stream(['user_login' => 'Shroud', 'user_name' => 'shroud']);

    expect(AlertPresenter::url($stream))->toBe('https://radar.example.com/channel/shroud')
        ->and(AlertPresenter::details($stream, 36, 48)['url'])->toBe('https://radar.example.com/channel/shroud')
        ->and(AlertPresenter::twitchUrl($stream))->toBe('https://www.twitch.tv/Shroud')
        ->and(app(AlertTemplateRenderer::class)->values($stream, ['rules' => ['A']]))
        ->url->toBe('https://www.twitch.tv/Shroud')
        ->watch_url->toBe('https://radar.example.com/channel/shroud');
});

test('the default click link is Twitch when the app url is local, and watch_url still points at the app', function () {
    config(['app.url' => 'http://localhost:8080']);
    $stream = new Stream(['user_login' => 'shroud', 'user_name' => 'shroud']);

    expect(AlertPresenter::url($stream))->toBe('https://www.twitch.tv/shroud')
        ->and(AlertPresenter::watchUrl($stream))->toBe('http://localhost:8080/channel/shroud')
        ->and(app(AlertTemplateRenderer::class)->values($stream, ['rules' => ['A']])['watch_url'])
        ->toBe('http://localhost:8080/channel/shroud');
});

test('watch_url falls back to Twitch for an invalid login', function () {
    config(['app.url' => 'https://radar.example.com']);

    expect(AlertPresenter::watchUrl(new Stream(['user_login' => '../admin'])))->toBe('https://www.twitch.tv/');
});

test('watch_url is not percent-encoded inside a link template', function () {
    config(['app.url' => 'https://radar.example.com']);
    $stream = new Stream(['user_login' => 'shroud', 'user_name' => 'shroud']);
    $template = ['version' => 2, 'click' => 'custom', 'click_url' => [['type' => 'field', 'field' => 'watch_url']]];

    $options = app(AlertTemplateRenderer::class)->options($template, $stream, ['rules' => ['A']]);

    expect($options['click'])->toBe('https://radar.example.com/channel/shroud');
});

test('appUrlIsPublic', function (string $url, bool $public) {
    config(['app.url' => $url]);

    expect(AlertPresenter::appUrlIsPublic())->toBe($public);
})->with([
    ['http://localhost', false],
    ['http://localhost:8080', false],
    ['http://foo.localhost', false],
    ['http://127.0.0.1:8000', false],
    ['http://127.5.5.5', false],
    ['http://[::1]:8000', false],
    ['http://0.0.0.0', false],
    ['http://192.168.1.5', true],
    ['https://radar.example.com', true],
    ['not a url', false],
]);
