<?php

namespace App\Livewire;

use App\Registration\SubmitEventRegistration;
use App\Registration\SubmitRegistrationStatus;
use App\Voting\Antibot\BotChallenge;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EventRegistrationForm extends Component
{
    private const SESSION_BINDING_KEY = 'registration.session-binding';

    public string $fullName = '';

    public string $email = '';

    public string $phone = '';

    public ?string $photoVideoConsent = null;

    public ?string $newsletterOptIn = null;

    public string $website = '';

    #[Locked]
    public string $formChallengeToken = '';

    public bool $registered = false;

    public ?string $statusMessage = null;

    public function mount(BotChallenge $botChallenge): void
    {
        abort_if(config('app.vota_archive_closed'), 403);

        $this->issueFormChallenge($botChallenge);
    }

    public function submit(SubmitEventRegistration $action, BotChallenge $botChallenge): void
    {
        abort_if(config('app.vota_archive_closed') || config('app.vota_results_read_only'), 403);

        if ($this->registered) {
            return;
        }

        $this->statusMessage = null;
        $this->fullName = trim($this->fullName);
        $this->phone = trim($this->phone);

        $validated = $this->validate([
            'fullName' => ['required', 'string', 'max:190'],
            'email' => ['required', 'email:rfc'],
            'phone' => ['required', 'string', 'min:6', 'max:30', 'regex:/^[0-9+\-\s()]+$/'],
            'photoVideoConsent' => ['required', 'in:si,no'],
            'newsletterOptIn' => ['required', 'in:si,no'],
        ], [
            'fullName.required' => 'Introduce tu nombre y apellidos.',
            'email.required' => 'Introduce un correo de contacto.',
            'email.email' => 'Introduce un correo con un formato válido.',
            'phone.required' => 'Introduce un teléfono de contacto.',
            'phone.regex' => 'Introduce un teléfono válido.',
            'photoVideoConsent.required' => 'Indica si autorizas el uso de fotos o vídeos.',
            'photoVideoConsent.in' => 'Indica si autorizas el uso de fotos o vídeos.',
            'newsletterOptIn.required' => 'Indica si quieres recibir la newsletter.',
            'newsletterOptIn.in' => 'Indica si quieres recibir la newsletter.',
        ]);

        try {
            $result = $action->execute(
                fullName: (string) $validated['fullName'],
                email: (string) $validated['email'],
                phone: (string) $validated['phone'],
                photoVideoConsent: $validated['photoVideoConsent'] === 'si',
                newsletterOptIn: $validated['newsletterOptIn'] === 'si',
                ipAddress: (string) request()->ip(),
                formChallengeToken: $this->formChallengeToken,
                sessionBinding: $this->sessionBinding(),
                honeypot: $this->website,
            );
        } catch (\Throwable $exception) {
            report($exception);
            $this->statusMessage = 'No hemos podido registrar tu plaza. Vuelve a intentarlo en unos minutos.';
            $this->focusField('registration-status');

            return;
        }

        match ($result->status) {
            SubmitRegistrationStatus::Closed => abort(403),
            SubmitRegistrationStatus::Registered,
            SubmitRegistrationStatus::AlreadyRegistered => $this->showConfirmation(),
            SubmitRegistrationStatus::RateLimited => $this->showRateLimited($botChallenge),
            SubmitRegistrationStatus::InvalidEmail => $this->showFieldError('email', 'registration-email', 'Introduce un correo con un formato válido.'),
            SubmitRegistrationStatus::BotRejected => $this->showGenericError($botChallenge),
        };
    }

    public function render(): View
    {
        return view('livewire.event-registration-form');
    }

    private function showConfirmation(): void
    {
        $this->registered = true;
        $this->fullName = '';
        $this->email = '';
        $this->phone = '';
        $this->photoVideoConsent = null;
        $this->newsletterOptIn = null;
        $this->website = '';
        $this->statusMessage = null;
    }

    private function showRateLimited(BotChallenge $botChallenge): void
    {
        $this->statusMessage = 'Has realizado demasiadas solicitudes. Espera unos minutos antes de volver a intentarlo.';
        $this->issueFormChallenge($botChallenge);
        $this->focusField('registration-status');
    }

    private function showGenericError(BotChallenge $botChallenge): void
    {
        $this->statusMessage = 'No hemos podido validar el formulario. Recarga la página e inténtalo de nuevo.';
        $this->issueFormChallenge($botChallenge);
        $this->focusField('registration-status');
    }

    private function showFieldError(string $field, string $target, string $message): void
    {
        $this->statusMessage = null;
        $this->addError($field, $message);
        $this->focusField($target);
    }

    private function focusField(string $target): void
    {
        $this->dispatch('registration-field-error', target: $target);
    }

    private function issueFormChallenge(BotChallenge $botChallenge): void
    {
        $this->formChallengeToken = $botChallenge->issue($this->sessionBinding());
    }

    private function sessionBinding(): string
    {
        $binding = session()->get(self::SESSION_BINDING_KEY);

        if (! is_string($binding) || $binding === '') {
            $binding = Str::random(64);
            session()->put(self::SESSION_BINDING_KEY, $binding);
        }

        return $binding;
    }
}
