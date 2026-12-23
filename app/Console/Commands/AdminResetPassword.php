<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AdminResetPassword extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'admin:reset-password {email : Email of the existing administrator account}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reset the password of an existing administrator account';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $argument = $this->argument('email');
        if (! is_string($argument)) {
            return self::FAILURE;
        }

        $email = Str::lower($argument);
        $admin = User::query()->where('email', $email)->first();

        if (! $admin instanceof User || $admin->is_admin !== true) {
            $this->components->error('No existe una cuenta de administrador con ese correo.');

            return self::FAILURE;
        }

        $password = $this->secret('New password');
        $confirmation = $this->secret('Confirm the new password');

        if ($password !== $confirmation) {
            $this->components->error('Las dos contraseñas no coinciden.');

            return self::FAILURE;
        }

        $validator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', Password::default()]],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        $admin->password = Hash::make((string) $password);
        $admin->save();

        $this->components->info('Contraseña actualizada correctamente.');

        return self::SUCCESS;
    }
}
