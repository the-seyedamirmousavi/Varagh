<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Identity\UserLookup;
use App\Services\Security\PasswordService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Creates the first administrator from VARAGH_ADMIN_EMAIL / VARAGH_ADMIN_PASSWORD (or the arguments) when
 * no account with that e-mail exists. Existing accounts are never modified.
 */
class BootstrapAdmin extends Command
{
    protected $signature = 'varagh:bootstrap-admin {email? : defaults to VARAGH_ADMIN_EMAIL} {password? : defaults to VARAGH_ADMIN_PASSWORD}';

    protected $description = 'Create the first administrator account';

    public function handle(PasswordService $passwords): int
    {
        $email = trim((string) ($this->argument('email') ?? config('varagh.admin.bootstrap_email')));
        $password = (string) ($this->argument('password') ?? config('varagh.admin.bootstrap_password'));
        if ($email === '' || $password === '') {
            $this->warn('No administrator configured (VARAGH_ADMIN_EMAIL / VARAGH_ADMIN_PASSWORD); nothing to do.');

            return self::SUCCESS;
        }
        if (UserLookup::emailExists($email)) {
            $this->info('An account with this e-mail exists already; left untouched.');

            return self::SUCCESS;
        }
        $username = (string) config('varagh.admin.bootstrap_username');
        if (UserLookup::usernameExists($username)) {
            $username .= '_'.base_convert((string) random_int(1000, 99999), 10, 36);
        }
        $now = Carbon::now();
        User::create([
            'email' => $email, 'username' => $username, 'password_hash' => $passwords->hash($password),
            'roles' => 'USER,ADMIN', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->info("Created administrator {$email}");

        return self::SUCCESS;
    }
}
