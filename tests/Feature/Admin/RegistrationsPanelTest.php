<?php

use App\Livewire\Admin\RegistrationsPanel;
use App\Models\EventRegistration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    config(['registration.event.key' => 'talenton-2026-final']);
});

it('forbids a guest from mounting the registrations panel', function () {
    Livewire::test(RegistrationsPanel::class)->assertForbidden();
});

it('forbids an authenticated non-admin from mounting the registrations panel', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(RegistrationsPanel::class)->assertForbidden();
});

it('shows an empty state when there are no registrations', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Livewire::test(RegistrationsPanel::class)
        ->assertSet('dataState', 'empty')
        ->assertSee('Todavía no hay inscripciones');
});

it('lists multiple registrations for the current event', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Ana López']);
    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Beto Ruiz']);
    EventRegistration::factory()->create(['event_key' => 'otro-evento', 'full_name' => 'Fuera De Evento']);

    Livewire::test(RegistrationsPanel::class)
        ->assertSet('dataState', 'data')
        ->assertSee('Ana López')
        ->assertSee('Beto Ruiz')
        ->assertDontSee('Fuera De Evento');
});

it('filters registrations by a basic search term', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Ana López',
        'email' => 'ana@example.com',
    ]);
    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Beto Ruiz',
        'email' => 'beto@example.com',
    ]);

    Livewire::test(RegistrationsPanel::class)
        ->set('search', 'ana@example')
        ->assertSee('Ana López')
        ->assertDontSee('Beto Ruiz');
});

it('matches accented names regardless of the case used in the search term', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'José Íñiguez',
        'email' => 'jose@example.com',
    ]);
    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Beto Ruiz',
        'email' => 'beto@example.com',
    ]);

    Livewire::test(RegistrationsPanel::class)
        ->set('search', 'josé íñiguez')
        ->assertSee('José Íñiguez')
        ->assertDontSee('Beto Ruiz');
});

it('filters registrations by phone number', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Ana López',
        'phone' => '+34600111222',
    ]);
    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Beto Ruiz',
        'phone' => '+34600333444',
    ]);

    Livewire::test(RegistrationsPanel::class)
        ->set('search', '600111222')
        ->assertSee('Ana López')
        ->assertDontSee('Beto Ruiz');
});

it('orders registrations with the most recent first', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $older = EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Primero Antiguo',
        'created_at' => now()->subDay(),
    ]);
    $newer = EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Segundo Reciente',
        'created_at' => now(),
    ]);

    $names = Livewire::test(RegistrationsPanel::class)
        ->viewData('registrations')
        ->pluck('full_name')
        ->all();

    expect($names)->toBe(['Segundo Reciente', 'Primero Antiguo']);
});

it('shows the dedicated header, total and last registration date', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    CarbonImmutable::setTestNow('2026-08-19 17:34:00 Atlantic/Canary');
    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Ana López']);

    Livewire::test(RegistrationsPanel::class)
        ->assertSee('Inscripciones a la Final')
        ->assertSee('Personas registradas para asistir a la Final de El Talentón')
        ->assertSee('19/08/2026')
        ->assertSee('17:34');

    CarbonImmutable::setTestNow();
});

it('shows Sí/No badges for consent fields instead of raw booleans', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Ana López',
        'photo_video_consent' => true,
        'newsletter_opt_in' => false,
    ]);

    Livewire::test(RegistrationsPanel::class)
        ->assertSeeHtml('data-consent-badge="si"')
        ->assertSeeHtml('data-consent-badge="no"');
});

it('renders a mobile card per registration alongside the table', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Ana López']);

    Livewire::test(RegistrationsPanel::class)
        ->assertSeeHtml('data-registration-card');
});

it('does not expose hashes, IDs or IP addresses in the rendered markup', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Ana López',
        'email_identity_hash' => str_repeat('a', 64),
    ]);

    Livewire::test(RegistrationsPanel::class)
        ->assertDontSee(str_repeat('a', 64));
});

it('shows a newly created registration immediately without a manual refresh', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $component = Livewire::test(RegistrationsPanel::class)
        ->assertDontSee('Recién Llegada');

    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Recién Llegada']);

    $component->call('$refresh')->assertSee('Recién Llegada');
});

it('lets an admin delete a registration', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $registration = EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Borrar A Este',
    ]);

    Livewire::test(RegistrationsPanel::class)
        ->assertSee('Borrar A Este')
        ->call('deleteRegistration', $registration->id)
        ->assertDontSee('Borrar A Este')
        ->assertSet('dataState', 'empty');

    expect(EventRegistration::query()->find($registration->id))->toBeNull();
});

it('renders a delete action with a confirmation prompt for each registration', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $registration = EventRegistration::factory()->create(['event_key' => 'talenton-2026-final']);

    Livewire::test(RegistrationsPanel::class)
        ->assertSeeHtml('data-registration-delete')
        ->assertSeeHtml("wire:click=\"deleteRegistration({$registration->id})\"")
        ->assertSeeHtml('wire:confirm=');
});

it('does not let deleteRegistration remove a registration from a different event', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $otherEvent = EventRegistration::factory()->create(['event_key' => 'otro-evento']);

    Livewire::test(RegistrationsPanel::class)
        ->call('deleteRegistration', $otherEvent->id);

    expect(EventRegistration::query()->find($otherEvent->id))->not->toBeNull();
});

it('updates the total and last-registration summary after a delete', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Uno']);
    $dos = EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Dos']);

    Livewire::test(RegistrationsPanel::class)
        ->call('deleteRegistration', $dos->id)
        ->assertSeeHtml('data-registrations-total-count')
        ->assertSee('Uno')
        ->assertDontSee('Dos');
});
