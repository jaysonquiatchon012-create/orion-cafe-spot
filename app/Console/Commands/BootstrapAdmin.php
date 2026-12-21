<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BootstrapAdmin extends Command
{
    protected $signature = 'orion:bootstrap-admin';

    protected $description = 'Create the first ORION administrator with a private terminal password prompt';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this command in an interactive terminal so the password can be entered privately.');

            return self::FAILURE;
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('The active database is not PostgreSQL. No account was created.');

            return self::FAILURE;
        }

        if (User::query()->where('role', 'admin')->exists()) {
            $this->error('An administrator already exists. Bootstrap can only create the first administrator.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Admin name', 'Jayson M. Quiatchon'));
        $email = strtolower(trim((string) $this->ask('Admin email', 'jaysonquiatchon012@gmail.com')));

        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Enter a valid name and email address. No account was created.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error('That email already belongs to an account. No account was created.');

            return self::FAILURE;
        }

        $password = $this->secret('Create a unique password (12+ characters)');
        $confirmation = $this->secret('Confirm the password');

        if (! is_string($password) || ! hash_equals($password, (string) $confirmation)) {
            $this->error('The passwords did not match. No account was created.');

            return self::FAILURE;
        }

        if (strlen($password) < 12
            || ! preg_match('/[a-z]/', $password)
            || ! preg_match('/[A-Z]/', $password)
            || ! preg_match('/[0-9]/', $password)
            || ! preg_match('/[^a-zA-Z0-9]/', $password)) {
            $this->error('Use at least 12 characters with uppercase and lowercase letters, a number, and a special character. No account was created.');

            return self::FAILURE;
        }

        try {
            User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'role' => 'admin',
                'account_status' => 'active',
            ]);
        } catch (\Throwable) {
            $this->error('Account creation failed. Check the database connection and whether another account was created.');

            return self::FAILURE;
        }

        $this->info('Initial administrator created successfully. The password was not displayed.');

        return self::SUCCESS;
    }
}
