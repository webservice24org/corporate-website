<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;

test('a guest is returned to their chosen product after registration', function () {
    Notification::fake();
    $this->get('/order/21/1')->assertRedirect(route('login'));
    $this->post('/register', [
        'name' => 'Test Customer',
        'email' => 'Sample@example.test',
        'password' => 'Example-test-2026',
        'password_confirmation' => 'Example-test-2026',
        'role' => 'dealer',
    ])->assertRedirect(url('/order/21/1'));
    $this->assertAuthenticated();
    expect(auth()->user()->getRoleNames()->all())->toBe(['general-customer']);
    $this->get('/erp/sales/website-orders')->assertForbidden();
});

test('a buyer can log in without submitting a role', function (string $role) {
    $user = User::factory()->create();
    $user->assignRole($role);
    $this->post('/login', [
        'email' => $user->email, 'password' => 'password',
    ])->assertRedirect(route('website.orders.index'));
    $this->assertAuthenticatedAs($user);
})->with(['general-customer', 'depot', 'dealer']);

test('a customer cannot see staff orders or claim another buyer type', function () {
    $user = User::factory()->create();
    $user->assignRole('general-customer');
    $this->actingAs($user)->get('/erp/sales/website-orders')->assertForbidden();
    $this->get('/account/orders/WEB-NOT-OWNED')->assertNotFound();
    $this->post('/order/1/1', ['role' => 'dealer'])->assertSessionHasErrors([
        'unit_id', 'quantity', 'division_id', 'district_id', 'upazila_id',
    ]);
});
