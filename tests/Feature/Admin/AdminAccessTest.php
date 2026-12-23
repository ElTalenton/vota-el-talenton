<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;

it('redirects guests away from the admin dashboard', function () {
    $this->get('/admin')->assertRedirect('/login');
});

it('does not expose public registration', function () {
    $this->get('/register')->assertNotFound();
    $this->get('/login')->assertDontSee('Sign up');

    expect(Features::enabled(Features::registration()))->toBeFalse();
});

it('forbids authenticated non-admin users from the admin dashboard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/admin')->assertForbidden();
});

it('allows authenticated admins to access the admin dashboard', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertSee('Administración');
});

it('creates an admin from interactive command input without exposing the password', function () {
    $password = Str::random(32);

    $this->artisan('admin:create')
        ->expectsQuestion('Name', 'Admin de prueba')
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsQuestion('Password', $password)
        ->doesntExpectOutputToContain($password)
        ->expectsOutput('Admin created successfully.')
        ->assertExitCode(0);

    $admin = User::query()->where('email', 'admin@example.test')->sole();

    expect($admin->name)->toBe('Admin de prueba')
        ->and($admin->is_admin)->toBeTrue()
        ->and(Hash::check($password, $admin->password))->toBeTrue();
});

it('rejects an invalid email when creating an admin', function () {
    $this->artisan('admin:create')
        ->expectsQuestion('Name', 'Admin de prueba')
        ->expectsQuestion('Email', 'not-an-email')
        ->expectsQuestion('Password', Str::random(32))
        ->expectsOutputToContain('must be a valid email address')
        ->assertExitCode(1);

    expect(User::query()->where('email', 'not-an-email')->exists())->toBeFalse();
});

it('rejects a password that does not meet the application password policy', function () {
    $this->artisan('admin:create')
        ->expectsQuestion('Name', 'Admin de prueba')
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsQuestion('Password', 'short')
        ->expectsOutputToContain('must be at least 8 characters')
        ->assertExitCode(1);

    expect(User::query()->where('email', 'admin@example.test')->exists())->toBeFalse();
});

it('normalizes a mixed-case admin email for canonical login', function () {
    $password = Str::random(32);

    $this->artisan('admin:create')
        ->expectsQuestion('Name', 'Admin de prueba')
        ->expectsQuestion('Email', 'Admin@Example.test')
        ->expectsQuestion('Password', $password)
        ->assertExitCode(0);

    expect(User::query()->where('email', 'admin@example.test')->exists())->toBeTrue()
        ->and(User::query()->where('email', 'Admin@Example.test')->exists())->toBeFalse();

    $this->post(route('login.store'), [
        'email' => 'admin@example.test',
        'password' => $password,
    ])->assertRedirect(route('admin.dashboard', absolute: false));

    $this->assertAuthenticated();
});

it('rejects a duplicate email when creating an admin', function () {
    User::factory()->create(['email' => 'admin@example.test']);

    $this->artisan('admin:create')
        ->expectsQuestion('Name', 'Another admin')
        ->expectsQuestion('Email', 'Admin@Example.test')
        ->expectsQuestion('Password', Str::random(32))
        ->expectsOutputToContain('has already been taken')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(1);
});
