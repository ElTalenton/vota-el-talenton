<?php

namespace App\Providers;

use App\Models\User;
use App\Voting\Antibot\BotChallenge;
use App\Voting\Antibot\SessionFormChallenge;
use App\Voting\Verification\LaravelMailVerificationCodeSender;
use App\Voting\Verification\LocalVerificationCodeSender;
use App\Voting\Verification\VerificationCodeSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(BotChallenge::class, SessionFormChallenge::class);
        $this->app->bind(
            VerificationCodeSender::class,
            fn () => app()->environment(['local', 'testing'])
                ? app(LocalVerificationCodeSender::class)
                : app(LaravelMailVerificationCodeSender::class),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Gate::define('access-admin', fn (User $user): bool => $user->is_admin === true);
        Gate::define('operate-voting', fn (User $user): bool => $user->is_admin === true && ! config('app.vota_results_read_only'));
        Gate::define('edit-account-settings', fn (User $user): bool => ! config('app.vota_results_read_only'));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
