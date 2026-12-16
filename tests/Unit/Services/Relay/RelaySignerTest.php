<?php

use App\Services\Relay\RelaySigner;

test('signatures match nginx secure_link_md5', function () {
    config(['relay.secret' => 'test-secret']);

    expect(app(RelaySigner::class)->sign('static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg'))
        ->toBe('6-JzCaCSL6dG2eY8Ig9qcg');
});

test('verify accepts the right signature only', function () {
    config(['relay.secret' => 'test-secret']);
    $signer = app(RelaySigner::class);
    $sig = $signer->sign('a/b');

    expect($signer->verify('a/b', $sig))->toBeTrue()
        ->and($signer->verify('a/c', $sig))->toBeFalse()
        ->and($signer->verify('a/b', 'x'.substr($sig, 1)))->toBeFalse();
});
