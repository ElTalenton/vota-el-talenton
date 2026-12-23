<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('resets the password of an existing admin by email', function () {
    $admin = User::factory()->create(['email' => 'admin@example.test', 'is_admin' => true]);

    $this->artisan('admin:reset-password', ['email' => 'admin@example.test'])
        ->expectsQuestion('New password', 'a-brand-new-secret-1')
        ->expectsQuestion('Confirm the new password', 'a-brand-new-secret-1')
        ->assertSuccessful();

    expect(Hash::check('a-brand-new-secret-1', $admin->fresh()->password))->toBeTrue();
});

it('fails when the two password entries do not match', function () {
    User::factory()->create(['email' => 'admin@example.test', 'is_admin' => true]);

    $this->artisan('admin:reset-password', ['email' => 'admin@example.test'])
        ->expectsQuestion('New password', 'a-brand-new-secret-1')
        ->expectsQuestion('Confirm the new password', 'does-not-match')
        ->assertFailed();
});

it('fails for an email that is not an admin account', function () {
    User::factory()->create(['email' => 'someone@example.com', 'is_admin' => false]);

    $this->artisan('admin:reset-password', ['email' => 'someone@example.com'])
        ->assertFailed();
});

it('fails for an email that does not exist', function () {
    $this->artisan('admin:reset-password', ['email' => 'ghost@example.com'])
        ->assertFailed();
});

it('never prints the new password to the console output', function () {
    User::factory()->create(['email' => 'admin@example.test', 'is_admin' => true]);

    $this->artisan('admin:reset-password', ['email' => 'admin@example.test'])
        ->expectsQuestion('New password', 'a-very-secret-value-9')
        ->expectsQuestion('Confirm the new password', 'a-very-secret-value-9')
        ->doesntExpectOutput('a-very-secret-value-9')
        ->assertSuccessful();
});
