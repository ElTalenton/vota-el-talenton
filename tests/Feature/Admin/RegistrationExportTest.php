<?php

use App\Http\Controllers\Admin\RegistrationExportController;
use App\Models\EventRegistration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    config(['registration.event.key' => 'talenton-2026-final']);
    CarbonImmutable::setTestNow('2026-08-19 12:00:00 UTC');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('exposes only an authenticated authorized POST export and repeats authorization in the controller', function () {
    $nonAdmin = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);

    $this->post('/admin/inscripciones/exportar')->assertRedirect('/login');
    $this->actingAs($nonAdmin)->post('/admin/inscripciones/exportar')->assertForbidden();
    $this->actingAs($admin)->get('/admin/inscripciones/exportar')->assertMethodNotAllowed();

    $this->actingAs($nonAdmin);
    expect(fn () => app(RegistrationExportController::class)())
        ->toThrow(AuthorizationException::class);
});

it('streams a private CSV with the expected fields and no identity hash', function () {
    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => 'Ana López',
        'email' => 'ana@example.com',
        'phone' => '+34600111222',
        'photo_video_consent' => true,
        'newsletter_opt_in' => false,
        'email_identity_hash' => str_repeat('a', 64),
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->post('/admin/inscripciones/exportar')->assertOk();
    $content = $response->streamedContent();
    $records = registrationParseCsv($content);

    $response
        ->assertDownload('el-talenton-2026-inscripciones-20260819T120000Z.csv')
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    expect($records)->toHaveCount(2)
        ->and($records[0])->toBe(['Nombre y apellidos', 'Correo', 'Teléfono', 'Fotos/vídeos', 'Newsletter', 'Inscrito en UTC'])
        ->and($records[1][0])->toBe('Ana López')
        ->and($records[1][1])->toBe('ana@example.com')
        ->and($records[1][3])->toBe('Si')
        ->and($records[1][4])->toBe('No')
        ->and($content)->not->toContain(str_repeat('a', 64));
});

it('neutralizes spreadsheet formulas in exported fields', function () {
    EventRegistration::factory()->create([
        'event_key' => 'talenton-2026-final',
        'full_name' => "=SUM(1,1)\r\nInjected",
        'email' => 'formula@example.com',
        'phone' => '+34600111222',
    ]);
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->post('/admin/inscripciones/exportar')->assertOk();
    $records = registrationParseCsv($response->streamedContent());

    expect($records[1][0])->toStartWith("'")->not->toContain("\r")->not->toContain("\n");
});

it('only exports registrations for the configured event', function () {
    EventRegistration::factory()->create(['event_key' => 'talenton-2026-final', 'full_name' => 'Dentro']);
    EventRegistration::factory()->create(['event_key' => 'otro-evento', 'full_name' => 'Fuera']);
    $admin = User::factory()->create(['is_admin' => true]);

    $response = $this->actingAs($admin)->post('/admin/inscripciones/exportar')->assertOk();
    $records = registrationParseCsv($response->streamedContent());
    $names = array_column(array_slice($records, 1), 0);

    expect($names)->toBe(['Dentro']);
});

/** @return list<list<string>> */
function registrationParseCsv(string $content): array
{
    $lines = array_values(array_filter(explode("\n", $content), fn (string $line): bool => $line !== ''));

    return array_map(
        fn (string $line): array => str_getcsv($line, ',', '"', ''),
        $lines,
    );
}
