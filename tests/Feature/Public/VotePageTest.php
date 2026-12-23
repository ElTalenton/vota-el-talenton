<?php

use App\Livewire\VotePage;
use App\Models\Project;
use App\Models\Vote;
use App\Models\VoteVerification;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\VerificationCodeSender;
use Carbon\CarbonImmutable;
use Database\Seeders\ProjectSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.key' => 'base64:'.base64_encode(str_repeat('p', 32)),
        'voting.identity_key' => 'vote-page-basic-test-key',
        'voting.rate_limits.request_email.max_attempts' => 50,
        'voting.rate_limits.verify_email.max_attempts' => 50,
    ]);
    CarbonImmutable::setTestNow('2026-08-13 18:00:00 UTC');
    Cache::flush();
    app()->bind(VerificationCodeSender::class, LocalVerificationCodeSender::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function votePageDocument(TestResponse|string $response): DOMDocument
{
    $html = $response instanceof TestResponse ? $response->getContent() : $response;
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return $document;
}

function publishedVoteProject(array $attributes = []): Project
{
    return Project::factory()->create(array_merge([
        'slug' => 'proyecto-voto-ficticio',
        'team_name' => '[EQUIPO FICTICIO VOTO]',
        'project_name' => '[PROYECTO FICTICIO VOTO]',
        'island' => '[ISLA FICTICIA VOTO]',
        'display_order' => 1,
        'is_published' => true,
    ], $attributes));
}

it('renders every published project in editorial order while voting is open', function () {
    votePageOpenWindow();
    $this->seed(ProjectSeeder::class);
    Project::factory()->create([
        'project_name' => '[PROYECTO NO PUBLICADO EN VOTO]',
        'display_order' => 0,
        'is_published' => false,
    ]);
    $expectedNames = Project::query()->published()->orderedForDisplay()->pluck('project_name')->all();
    $response = $this->get('/votar')->assertOk();
    $xpath = new DOMXPath(votePageDocument($response));
    $renderedNames = collect(iterator_to_array($xpath->query('//main//fieldset[@data-vote-projects]//label//strong')))
        ->map(fn (DOMElement $heading): string => trim($heading->textContent))
        ->all();

    expect($expectedNames)->toHaveCount(9)
        ->and($renderedNames)->toBe($expectedNames)
        ->and($xpath->query('//main//h1')->length)->toBe(1)
        ->and($xpath->query('//main//fieldset[@data-vote-projects]//input[@type="radio"]')->length)->toBe(9);

    $response->assertDontSee('[PROYECTO NO PUBLICADO EN VOTO]');
});

it('preselects only a published candidature from the query string', function () {
    votePageOpenWindow();
    $project = publishedVoteProject(['slug' => 'equipo-a&b']);
    $response = $this->get('/votar?proyecto=equipo-a%26b')->assertOk();
    $xpath = new DOMXPath(votePageDocument($response));

    expect(trim($xpath->evaluate('string(//main//*[@data-vote-summary]//*[@data-summary="project"])')))->toBe($project->project_name)
        ->and($xpath->query('//main//input[@id="vote-email"]')->length)->toBe(1)
        ->and($xpath->query('//main//fieldset[@data-vote-projects]')->length)->toBe(0);
});

it('preselects Ruta Sonora under its new official Salitre Records name at its unchanged slug', function () {
    votePageOpenWindow();
    $this->seed(ProjectSeeder::class);
    $response = $this->get('/votar?proyecto=gran-canaria-ruta-sonora')->assertOk();
    $xpath = new DOMXPath(votePageDocument($response));

    expect(trim($xpath->evaluate('string(//main//*[@data-vote-summary]//*[@data-summary="project"])')))
        ->toBe('Ruta Sonora (Salitre Records)');
});

it('keeps invalid and unpublished query selections empty with a neutral message', function (string $query) {
    votePageOpenWindow();
    publishedVoteProject(['slug' => 'candidatura-oculta', 'is_published' => false]);
    publishedVoteProject(['slug' => 'otra-publicada', 'display_order' => 2]);
    $response = $this->get('/votar?proyecto='.$query)->assertOk();

    $response->assertSee('No hemos encontrado esa candidatura. Elige una de la lista.');
})->with(['no-existe', 'candidatura-oculta']);

it('reconciles a valid project when browser history restores the query property', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();

    Livewire::test(VotePage::class)
        ->assertSet('screen', 'selection')
        ->set('proyecto', $project->slug)
        ->assertSet('selectedProjectSlug', $project->slug)
        ->assertSet('screen', 'email')
        ->set('proyecto', null)
        ->assertSet('selectedProjectSlug', null)
        ->assertSet('screen', 'selection');
});

it('abandons an unverified flow when browser history clears the selected project', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'history-pending@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();

    $component
        ->set('proyecto', null)
        ->assertSet('screen', 'selection')
        ->assertSet('maskedEmail', null);

    expect($verification->fresh()->active_slot)->toBeNull()
        ->and($verification->fresh()->email_encrypted)->toBeNull()
        ->and($verification->fresh()->flow_token_hash)->toBeNull();
});

it('rejects invalid and unpublished project property updates from browser history', function (string $slug, bool $published) {
    votePageOpenWindow();
    publishedVoteProject(['slug' => $slug, 'is_published' => $published]);

    Livewire::test(VotePage::class)
        ->set('proyecto', $slug)
        ->assertSet('proyecto', null)
        ->assertSet('selectedProjectSlug', null)
        ->assertSet('screen', 'selection')
        ->assertSee('No hemos encontrado esa candidatura. Elige una de la lista.');
})->with([
    'unpublished' => ['candidatura-oculta', false],
]);

it('does not steal focus on initial render and dispatches focus only after an interactive screen change', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $response = $this->get('/votar?proyecto='.$project->slug)->assertOk();
    $xpath = new DOMXPath(votePageDocument($response));
    $target = $xpath->query('//*[@id="vote-screen-title"]')->item(0);

    expect($target)->toBeInstanceOf(DOMElement::class)
        ->and($target->getAttribute('tabindex'))->toBe('-1')
        ->and($target->hasAttribute('data-programmatic-focus'))->toBeTrue()
        ->and($target->hasAttribute('x-init'))->toBeFalse();

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->assertNotDispatched('vote-screen-changed')
        ->set('email', 'focus@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertNotDispatched('vote-field-error')
        ->assertDispatched('vote-screen-changed');
});

it('routes same-screen field errors to the affected control without replacing heading focus on transitions', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'correo-invalido')
        ->call('submitEmail')
        ->assertSet('screen', 'email')
        ->assertHasErrors(['email' => 'email'])
        ->assertDispatched('vote-field-error', target: 'vote-email')
        ->assertNotDispatched('vote-screen-changed');
    $xpath = new DOMXPath(votePageDocument($component->html()));
    $root = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " vote-page ")]')->item(0);

    expect($root)->toBeInstanceOf(DOMElement::class)
        ->and($root->hasAttribute('x-on:vote-field-error.window'))->toBeTrue()
        ->and($root->getAttribute('x-on:vote-field-error.window'))->toContain('$event.detail.target')
        ->and($root->getAttribute('x-on:vote-field-error.window'))->toContain('.focus()');
});

it('marks and restores focus to the candidature group when continuing without a selection', function () {
    votePageOpenWindow();
    publishedVoteProject();
    $component = Livewire::test(VotePage::class)
        ->call('continueWithProject')
        ->assertHasErrors(['selectedProjectSlug' => 'required'])
        ->assertDispatched('vote-field-error', target: 'vote-projects')
        ->assertNotDispatched('vote-screen-changed');
    $xpath = new DOMXPath(votePageDocument($component->html()));
    $fieldset = $xpath->query('//fieldset[@data-vote-projects]')->item(0);
    $root = $xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " vote-page ")]')->item(0);

    expect($fieldset)->toBeInstanceOf(DOMElement::class)
        ->and($fieldset->getAttribute('id'))->toBe('vote-projects')
        ->and($fieldset->getAttribute('tabindex'))->toBe('-1')
        ->and($fieldset->getAttribute('aria-invalid'))->toBe('true')
        ->and($fieldset->getAttribute('aria-describedby'))->toContain('vote-project-error')
        ->and($xpath->query('//*[@id="vote-project-error" and @role="alert"]')->length)->toBe(1)
        ->and($root)->toBeInstanceOf(DOMElement::class)
        ->and($root->getAttribute('x-on:vote-field-error.window'))->toContain('vote-projects');
});

it('continues a valid email without client anti-bot fields', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'correo-valido@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertHasNoErrors(['email'])
        ->assertSee('Código enviado')
        ->assertDontSee('correo-valido@example.test')
        ->assertDispatched('vote-screen-changed');

    expect(VoteVerification::query()->count())->toBe(1);
});

it('shows spam guidance before requesting a verification code', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();

    $this->get('/votar?proyecto='.$project->slug)
        ->assertOk()
        ->assertSee('Si no encuentras el correo en tu bandeja de entrada, revisa Spam o Correo no deseado.');
});

it('repeats spam guidance while entering the code without changing the verification flow', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();

    Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'spam-guidance@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertSee('¿No ves el correo? Revisa Spam o Correo no deseado.');

    expect(VoteVerification::query()->count())->toBe(1)
        ->and(Vote::query()->count())->toBe(0)
        ->and(config('voting.delivery.mailer'))->toBe('verification');
});

it('does not render a voting honeypot field', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $response = $this->get('/votar?proyecto='.$project->slug)->assertOk();
    $xpath = new DOMXPath(votePageDocument($response));

    expect($xpath->query('//main//input[@id="vote-website"]')->length)->toBe(0)
        ->and($response->getContent())->not->toContain('vote-page__honeypot');
});

it('allows two verified voters from the same request address to vote once each', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();

    $first = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'shared-network-first@example.test')
        ->call('submitEmail');
    $firstCode = app(LocalVerificationCodeSender::class)->peek((string) VoteVerification::query()->latest('id')->value('public_id'));
    $first->set('code', $firstCode)->call('submitCode')->call('confirmVote')->assertSet('screen', 'success');

    session()->forget('voting.public-flow');

    $second = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'shared-network-second@example.test')
        ->call('submitEmail');
    $secondCode = app(LocalVerificationCodeSender::class)->peek((string) VoteVerification::query()->latest('id')->value('public_id'));
    $second->set('code', $secondCode)->call('submitCode')->call('confirmVote')->assertSet('screen', 'success');

    expect(VoteVerification::query()->count())->toBe(2)
        ->and(Vote::query()->count())->toBe(2);
});

it('focuses one form status for resend waiting states without marking the code invalid', function (int $requestLimit, string $message) {
    config(['voting.rate_limits.request_email.max_attempts' => $requestLimit]);
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'resend-wait@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->call('resendCode')
        ->assertSet('screen', 'code')
        ->assertHasNoErrors(['code'])
        ->assertSet('statusMessage', $message)
        ->assertDispatched('vote-field-error', target: 'vote-request-status')
        ->assertNotDispatched('vote-screen-changed');
    $xpath = new DOMXPath(votePageDocument($component->html()));
    $input = $xpath->query('//input[@id="vote-code"]')->item(0);
    $status = $xpath->query('//*[@id="vote-request-status" and normalize-space()="'.$message.'"]')->item(0);

    expect($input)->toBeInstanceOf(DOMElement::class)
        ->and($input->getAttribute('aria-invalid'))->toBe('false')
        ->and($status)->toBeInstanceOf(DOMElement::class)
        ->and($status->getAttribute('tabindex'))->toBe('-1')
        ->and($xpath->query('//p[normalize-space()="'.$message.'"]')->length)->toBe(1);
})->with([
    'cooldown' => [50, 'Espera 60 segundos antes de solicitar otro código.'],
    'rate limited' => [1, 'Has realizado demasiadas solicitudes. Espera unos minutos antes de continuar.'],
]);

it('returns an expired resend session to the email screen with one announcement and heading focus', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $message = 'La sesión ha caducado. Introduce de nuevo tu correo.';
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'expired-resend@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'code');
    VoteVerification::query()->sole()->forceFill([
        'flow_token_hash' => hash('sha256', 'different-flow-token'),
    ])->save();

    $component
        ->call('resendCode')
        ->assertSet('screen', 'email')
        ->assertSet('statusMessage', $message)
        ->assertSessionMissing('voting.public-flow')
        ->assertDispatched('vote-screen-changed')
        ->assertNotDispatched('vote-field-error');
    $xpath = new DOMXPath(votePageDocument($component->html()));

    expect($xpath->query('//h2[@id="vote-screen-title" and @data-vote-focus and normalize-space()="Introduce tu correo"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="vote-request-status" and normalize-space()="'.$message.'"]')->length)->toBe(1)
        ->and($xpath->query('//p[normalize-space()="'.$message.'"]')->length)->toBe(1);
});

it('selects a published candidature and allows changing it before personal data is submitted', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();

    Livewire::test(VotePage::class)
        ->call('continueWithProject')
        ->assertHasErrors(['selectedProjectSlug' => 'required'])
        ->set('selectedProjectSlug', $project->slug)
        ->call('continueWithProject')
        ->assertSet('screen', 'email')
        ->assertSet('proyecto', $project->slug)
        ->call('changeProject')
        ->assertSet('screen', 'selection')
        ->assertSet('proyecto', null)
        ->assertSet('selectedProjectSlug', null);
});

it('revalidates publication during later Livewire interactions', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])->test(VotePage::class);
    $project->update(['is_published' => false]);

    $component->set('email', 'votante@example.test')
        ->call('submitEmail')
        ->assertSet('screen', 'selection')
        ->assertSet('proyecto', null)
        ->assertSee('No hemos encontrado esa candidatura. Elige una de la lista.');
});

it('associates an invalid email error with the email field', function () {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'correo-invalido')
        ->call('submitEmail')
        ->assertHasErrors(['email' => 'email']);
    $xpath = new DOMXPath(votePageDocument($component->html()));
    $input = $xpath->query('//input[@id="vote-email"]')->item(0);

    expect($input)->toBeInstanceOf(DOMElement::class)
        ->and($input->getAttribute('aria-invalid'))->toBe('true')
        ->and($input->getAttribute('aria-describedby'))->toContain('vote-email-error')
        ->and($xpath->query('//*[@id="vote-email-error" and @role="alert"]')->length)->toBe(1);
});

it('uses one accessible six digit code field and rejects malformed values', function (string $code) {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', 'votante@example.test')
        ->call('submitEmail')
        ->set('code', $code)
        ->call('submitCode')
        ->assertHasErrors(['code'])
        ->assertDispatched('vote-field-error', target: 'vote-code')
        ->assertNotDispatched('vote-screen-changed')
        ->assertSet('screen', 'code');
    $xpath = new DOMXPath(votePageDocument($component->html()));
    $input = $xpath->query('//input[@id="vote-code"]')->item(0);

    expect($input)->toBeInstanceOf(DOMElement::class)
        ->and($input->getAttribute('inputmode'))->toBe('numeric')
        ->and($input->getAttribute('autocomplete'))->toBe('one-time-code')
        ->and($input->getAttribute('pattern'))->toBe('[0-9]{6}')
        ->and($input->getAttribute('maxlength'))->toBe('6')
        ->and($input->getAttribute('aria-describedby'))->toContain('vote-code-error');
})->with(['12345', '12ab56']);

it('announces rejected verification codes once beside the field and restores focus there', function (string $state, string $message) {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', $state.'@example.test')
        ->call('submitEmail');
    $verification = VoteVerification::query()->sole();

    if ($state === 'expired') {
        $verification->update(['expires_at' => now()]);
    } elseif ($state === 'rate-limited') {
        config(['voting.rate_limits.verify_email.max_attempts' => 1]);
        $verification->forceFill(['code_hash' => Hash::make('654321')])->save();
        $component->set('code', '123456')->call('submitCode');
    } else {
        $verification->forceFill(['code_hash' => Hash::make('654321')])->save();
    }

    $component
        ->set('code', '123456')
        ->call('submitCode')
        ->assertSet('screen', 'code')
        ->assertHasErrors(['code'])
        ->assertSet('statusMessage', null)
        ->assertDispatched('vote-field-error', target: 'vote-code')
        ->assertNotDispatched('vote-screen-changed');
    $xpath = new DOMXPath(votePageDocument($component->html()));
    $input = $xpath->query('//input[@id="vote-code"]')->item(0);

    expect($input)->toBeInstanceOf(DOMElement::class)
        ->and($input->getAttribute('aria-invalid'))->toBe('true')
        ->and($input->getAttribute('aria-describedby'))->toContain('vote-code-error')
        ->and($xpath->query('//p[@id="vote-code-error" and @role="alert" and normalize-space()="'.$message.'"]')->length)->toBe(1)
        ->and($xpath->query('//*[@id="vote-code-status"]')->length)->toBe(0)
        ->and($xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " vote-page__status ")]//p[normalize-space()="'.$message.'"]')->length)->toBe(0);
})->with([
    'incorrect' => ['incorrect', 'El código no coincide. Revisa las seis cifras.'],
    'expired' => ['expired', 'El código ha caducado. Solicita uno nuevo para continuar.'],
    'rate limited' => ['rate-limited', 'Has realizado demasiados intentos. Espera unos minutos antes de continuar.'],
]);

it('masks quoted and Unicode mailboxes without exposing the full address', function (string $email, string $mask, string $secret) {
    votePageOpenWindow();
    $project = publishedVoteProject();
    $component = Livewire::withQueryParams(['proyecto' => $project->slug])
        ->test(VotePage::class)
        ->set('email', $email)
        ->call('submitEmail')
        ->assertSet('screen', 'code')
        ->assertSet('maskedEmail', $mask)
        ->assertSee($mask)
        ->assertDontSee($secret)
        ->assertDontSee($email);

    expect(mb_check_encoding($component->html(), 'UTF-8'))->toBeTrue();
})->with([
    'final separator in quoted local part' => ['"a@secret-part"@example.com', '"***@example.com', 'secret-part'],
    'multibyte local part' => ['é@example.com', 'é***@example.com', 'é@example.com'],
]);

it('keeps the focus target and responsive reduced-motion styles', function () {
    votePageOpenWindow();
    $this->seed(ProjectSeeder::class);
    $response = $this->get('/votar')->assertOk();
    $xpath = new DOMXPath(votePageDocument($response));
    $stylesheet = file_get_contents(resource_path('css/app.css'));

    expect($xpath->query('//main//section[contains(concat(" ", normalize-space(@class), " "), " vote-page ") and @aria-labelledby="vote-title"]')->length)->toBe(1)
        ->and($xpath->query('//main//fieldset/legend[normalize-space()="Elige una candidatura"]')->length)->toBe(1)
        ->and($xpath->query('//main//*[@role="status" and @aria-live="polite"]')->length)->toBeGreaterThanOrEqual(1)
        ->and($xpath->query('//main//h2[@tabindex="-1" and @data-vote-focus]')->length)->toBe(1)
        ->and($stylesheet)->toMatch('/\.vote-page\s*\{[^}]*padding:/s')
        ->and($stylesheet)->toMatch('/@media\s*\(max-width:\s*480px\)\s*\{[^}]*\.vote-page/s')
        ->and($stylesheet)->toContain('@media (prefers-reduced-motion: reduce)')
        ->and($stylesheet)->toMatch('/\[data-programmatic-focus\]:focus\s*\{[^}]*outline:\s*none/s')
        ->and($stylesheet)->toMatch('/\.vote-page input:focus-visible[^\{]*\{[^}]*outline:/s');

    $response
        ->assertSee('Un voto por correo verificado con controles adicionales')
        ->assertDontSee('Un voto por persona')
        ->assertDontSee('OTP', false)
        ->assertDontSee('token', false)
        ->assertDontSee('autentícate', false)
        ->assertDontSee('Google', false)
        ->assertDontSee('/resultados', false)
        ->assertDontSee('ranking', false)
        ->assertDontSee('recuento', false);
});

it('keeps public results routes absent across expected variants', function (string $url) {
    $this->get($url)->assertNotFound();
})->with(['/resultados', '/resultados/', '/resultados/parciales', '/resultados?candidatura=uno']);
