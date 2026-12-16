<?php

use App\Support\DerivedSecret;

test('derives stable, purpose-specific secrets', function () {
    $a = DerivedSecret::fromAppKey('one');
    expect($a)->toMatch('/^[0-9a-f]{64}$/')
        ->and(DerivedSecret::fromAppKey('one'))->toBe($a)
        ->and(DerivedSecret::fromAppKey('two'))->not->toBe($a)
        ->and(DerivedSecret::fromAppKey('one', 20))->toBe(substr($a, 0, 20));
});
