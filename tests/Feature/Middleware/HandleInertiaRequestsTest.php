<?php

test('shares no account counts or app settings', function () {
    $this->get('/following')
        ->assertInertia(fn ($page) => $page
            ->missing('stats')
            ->missing('appSettings')
        );
});

test('shares the signed-in user without credentials or SSO identifiers', function () {
    $this->get('/following')
        ->assertInertia(fn ($page) => $page
            ->has('auth.user', fn ($user) => $user
                ->has('id')->has('name')->has('email')
                ->where('role', 'admin')
                ->where('is_admin', true)
                ->missing('password')
                ->missing('oidc_subject')
                ->etc()
            )
        );
});

test('shares flash success message', function () {
    $this->withSession(['success' => 'It worked!'])
        ->get('/following')
        ->assertInertia(fn ($page) => $page
            ->where('flash.success', 'It worked!')
        );
});
