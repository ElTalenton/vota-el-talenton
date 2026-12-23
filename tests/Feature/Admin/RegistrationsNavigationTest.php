<?php

use App\Livewire\Admin\RegistrationsPanel;
use App\Models\EventRegistration;
use App\Models\User;

beforeEach(function () {
    config(['registration.event.key' => 'talenton-2026-final']);
});

it('shows a dedicated Inscripciones entry in the admin navigation', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('Inscripciones')
        ->assertSee(route('admin.registrations'));
});

it('redirects a guest away from the dedicated registrations page', function () {
    $this->get(route('admin.registrations'))->assertRedirect('/login');
});

it('forbids a non-admin from the dedicated registrations page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.registrations'))
        ->assertForbidden();
});

it('lets an admin open the dedicated registrations page and see the registration data', function () {
    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Ana López']);

    $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->get(route('admin.registrations'))
        ->assertOk()
        ->assertSeeLivewire(RegistrationsPanel::class)
        ->assertSee('Inscripciones a la Final')
        ->assertSee('Ana López');
});

it('exposes the CSV export button labelled "Exportar CSV"', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->get(route('admin.registrations'))
        ->assertSee('Exportar CSV');
});
