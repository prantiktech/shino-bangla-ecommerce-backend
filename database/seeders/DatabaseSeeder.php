<?php

namespace Database\Seeders;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);
        $this->call(BangladeshLocationSeeder::class);

        $this->seedFirstAdministrator();
    }

    /**
     * Create the initial super administrator from the environment.
     *
     * Nothing is created unless ADMIN_PASSWORD is set, so running this seeder
     * on a fresh production database cannot quietly install an account with a
     * password that is public knowledge.
     */
    protected function seedFirstAdministrator(): void
    {
        $email = (string) config('security.admin.email');
        $password = (string) config('security.admin.password');

        if ($email === '' || $password === '') {
            $this->command?->warn('Skipping the administrator: set ADMIN_EMAIL and ADMIN_PASSWORD to create one.');

            return;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->command?->info("Administrator {$email} already exists.");

            return;
        }

        $user = User::create([
            'name' => (string) config('security.admin.name'),
            'email' => $email,
            'password' => $password,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();
        $user->assignRole(RoleName::SuperAdmin->value);

        Log::info('Seeded the first administrator.', ['email' => $email]);

        $this->command?->info("Created super administrator {$email}.");
    }
}
