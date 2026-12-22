<?php

use App\Support\Preferences;

test('defaults are returned when nothing is stored', function () {
    $chat = Preferences::normalise('chat', null);

    expect($chat)->toBe(Preferences::defaults('chat'))
        ->and($chat['font_size'])->toBe(14)
        ->and($chat['line_spacing'])->toBe('default')
        ->and($chat['separator_color'])->toBe('#80808040')
        ->and($chat['emote_spacing'])->toBe(0.125)
        ->and($chat['emote_scale'])->toBe(1.0)
        ->and($chat['localized_names'])->toBe('display');
});

test('unknown keys are dropped and out-of-range numbers clamped', function () {
    $chat = Preferences::normalise('chat', ['font_size' => 99, 'emote_scale' => 0.1, 'emote_spacing' => 0.3, 'foo' => 'bar']);

    expect($chat['font_size'])->toBe(24)
        ->and($chat['emote_scale'])->toBe(0.5)
        // Rounded to the slider's step of 0.125.
        ->and($chat['emote_spacing'])->toBe(0.25)
        ->and($chat)->not->toHaveKey('foo');
});

test('an unknown enum value falls back to the default', function () {
    expect(Preferences::normalise('chat', ['timestamps' => 'sometimes'])['timestamps'])->toBe('hide');
});

test('a value that is not JSON gives the defaults', function () {
    expect(Preferences::normalise('chat', '{oops'))->toBe(Preferences::defaults('chat'))
        ->and(Preferences::normalise('chat', '"a string"'))->toBe(Preferences::defaults('chat'))
        ->and(Preferences::normalise('chat', '{"font_size":16}')['font_size'])->toBe(16);
});

test('a string where a bool belongs is coerced or reset', function () {
    expect(Preferences::normalise('chat', ['reverse' => '1'])['reverse'])->toBeTrue()
        ->and(Preferences::normalise('chat', ['reverse' => 'yes'])['reverse'])->toBeFalse()
        ->and(Preferences::normalise('chat', ['font_size' => '16'])['font_size'])->toBe(16)
        ->and(Preferences::normalise('chat', ['font_size' => 'big'])['font_size'])->toBe(14);
});

test('a color is kept in lower case and a bad one is reset', function () {
    expect(Preferences::normalise('chat', ['separator_color' => '#AABBCC'])['separator_color'])->toBe('#aabbcc')
        ->and(Preferences::normalise('chat', ['separator_color' => 'red'])['separator_color'])->toBe('#80808040');
});

test('errors names the field path', function () {
    expect(Preferences::errors('chat', ['separator_color' => 'red']))->toHaveKey('chat.separator_color')
        ->and(Preferences::errors('chat', ['font_size' => 99]))->toHaveKey('chat.font_size')
        ->and(Preferences::errors('chat', ['timestamps' => 'sometimes']))->toHaveKey('chat.timestamps')
        ->and(Preferences::errors('chat', ['reverse' => 'yes']))->toHaveKey('chat.reverse');
});

test('valid values and unknown keys give no errors', function () {
    expect(Preferences::errors('chat', ['font_size' => 16, 'reverse' => true, 'separator_color' => '#00000080', 'later_option' => 1]))->toBe([]);
});

test('only known kinds are accepted', function () {
    Preferences::defaults('nope');
})->throws(InvalidArgumentException::class);

test('rule lists are capped and validated', function () {
    $rule = ['pattern' => 'kampf'];

    expect(Preferences::errors('chat', ['phrase_rules' => array_fill(0, 101, $rule)]))->toHaveKey('chat.phrase_rules')
        ->and(Preferences::errors('chat', ['phrase_rules' => [['pattern' => str_repeat('a', 201)]]]))->toHaveKey('chat.phrase_rules.0.pattern')
        ->and(Preferences::errors('chat', ['phrase_rules' => [['regex' => true]]]))->toHaveKey('chat.phrase_rules.0.pattern')
        ->and(Preferences::errors('chat', ['highlight_users' => [['login' => 'Not Valid!', 'color' => '#ff0000']]]))->toHaveKey('chat.highlight_users.0.login')
        ->and(Preferences::errors('chat', ['highlight_badges' => [['badge' => 'moderator/1', 'color' => 'red']]]))->toHaveKey('chat.highlight_badges.0.color')
        ->and(Preferences::errors('chat', ['phrase_rules' => 'kampf']))->toHaveKey('chat.phrase_rules')
        ->and(Preferences::errors('chat', ['phrase_rules' => [$rule], 'highlight_badges' => [['badge' => 'subscriber/3000']]]))->toBe([]);
});

test('rule lists are normalised with defaults and bad entries dropped', function () {
    $chat = Preferences::normalise('chat', [
        'phrase_rules' => [['pattern' => 'kampf'], ['pattern' => ''], 'junk', ['pattern' => 'bid', 'case' => true]],
        'highlight_users' => [['login' => ' Viewer_One ', 'color' => '#FF0000']],
    ]);

    expect($chat['phrase_rules'])->toBe([
        ['pattern' => 'kampf', 'regex' => false, 'case' => false, 'whole_word' => true, 'enabled' => true],
        ['pattern' => 'bid', 'regex' => false, 'case' => true, 'whole_word' => true, 'enabled' => true],
    ])
        ->and($chat['highlight_users'])->toBe([['login' => 'viewer_one', 'color' => '#ff0000']])
        ->and(count(Preferences::normalise('chat', ['phrase_rules' => array_fill(0, 150, ['pattern' => 'a'])])['phrase_rules']))->toBe(100);
});

test('deleted messages are removed by default', function () {
    expect(Preferences::defaults('chat')['deleted_style'])->toBe('delete')
        ->and(Preferences::normalise('chat', ['deleted_style' => 'dimmed'])['deleted_style'])->toBe('dimmed');
});

test('player defaults and ranges', function () {
    expect(Preferences::defaults('player'))->toBe([
        'always_theatre' => false,
        'latency_readout' => true,
        'auto_restart' => false,
        'restart_delay' => 40,
        'start_time_tooltip' => true,
        'click_left' => 'play',
        'click_middle' => 'none',
        'click_right' => 'none',
        'wheel_volume' => 'off',
        'volume_step' => 5,
        'miniplayer' => true,
        'chapters_on_bar' => false,
        'letter_shortcuts' => true,
    ])
        ->and(Preferences::normalise('player', ['restart_delay' => 5])['restart_delay'])->toBe(10)
        ->and(Preferences::normalise('player', ['restart_delay' => 43])['restart_delay'])->toBe(45)
        ->and(Preferences::normalise('player', ['click_left' => 'jump'])['click_left'])->toBe('play')
        ->and(Preferences::normalise('player', ['miniplayer' => 'maybe'])['miniplayer'])->toBeTrue()
        ->and(Preferences::errors('player', ['volume_step' => 50]))->toHaveKey('player.volume_step');
});
