<?php

test('shared props carry app version and repository', function () {
    config(['app.version' => '1.4.0']);

    $this->get('/')
        ->assertInertia(fn ($page) => $page
            ->where('app.version', '1.4.0')
            ->where('app.repository', 'https://github.com/Lur1fa/StreamRadar')
        );
});

test('version falls back when unset', function () {
    config(['app.version' => null]);

    $this->get('/')
        ->assertInertia(fn ($page) => $page
            ->where('app.version', fn ($version) => is_string($version) && $version !== '')
        );
});
