<?php

use Illuminate\Support\Facades\Broadcast;

test('the reverb broadcaster gives the Pusher client a short request timeout', function () {
    config(['broadcasting.default' => 'reverb']);

    $pusher = Broadcast::connection('reverb')->getPusher();

    $settings = (new ReflectionProperty($pusher, 'settings'))->getValue($pusher);

    expect($settings['timeout'])->toBe(2);
});
