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
