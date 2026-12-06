<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    /**
     * Create (or update) the admin account from ADMIN_EMAIL / ADMIN_PASSWORD
     * in .env. Nothing is hardcoded and the password is never printed.
     */
    public function run(): void
    {
        $email    = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');

        if (! $email || ! $password) {
            $this->command->warn('ADMIN_EMAIL and ADMIN_PASSWORD are not set in .env; admin user not seeded.');
            return;
        }

        User::updateOrCreate(
            ['email' => $email],
            [
                'name'              => env('ADMIN_NAME', 'IA Administrator'),
                'password'          => Hash::make($password),
                'is_admin'          => true,
                'status'            => 'approved',
                'email_verified_at' => now(),
            ]
        );

        $this->command->info("Admin user seeded: {$email}");
    }
}
