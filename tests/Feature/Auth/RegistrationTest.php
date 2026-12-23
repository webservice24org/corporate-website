<?php

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'roles' => ['depot', 'dealer', 'super-admin'],
        'email' => 'test@example.com',
        'password' => 'Strong-pass-2026',
        'password_confirmation' => 'Strong-pass-2026',
    ]);

    $this->assertAuthenticated();
    expect(auth()->user()->getRoleNames()->all())->toBe(['general-customer']);
    $response->assertRedirect(route('website.orders.index', absolute: false));
});

test('public registration rejects weak passwords', function () {
    $this->post('/register', [
        'name' => 'Weak Password', 'email' => 'weak@example.com',
        'password' => 'password', 'password_confirmation' => 'password',
    ])->assertSessionHasErrors('password');
    $this->assertGuest();
});
