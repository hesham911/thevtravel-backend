<?php

namespace Database\Seeders;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Throwable;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('auth_features.super_admin.email');
        $password = config('auth_features.super_admin.password');

        if (! is_string($email) || $email === '' || ! is_string($password) || $password === '') {
            $this->command?->warn('Admin initialization skipped. Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD, then run php artisan db:seed --class=SuperAdminSeeder --force. Remaining application data will still be seeded.');

            return;
        }

        if (Admin::withTrashed()->where('email', $email)->exists()) {
            return;
        }

        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->fails()) {
            $this->command?->warn('Admin initialization skipped: invalid SUPER_ADMIN_EMAIL. Configure a valid email of at most 255 characters, then run php artisan db:seed --class=SuperAdminSeeder --force. Remaining application data will still be seeded.');

            return;
        }

        try {
            $password = Hash::make($password);
        } catch (Throwable) {
            $this->command?->warn('Admin initialization skipped: SUPER_ADMIN_PASSWORD cannot be hashed by the configured hashing driver. Check the driver input limits and update the configuration, then run php artisan db:seed --class=SuperAdminSeeder --force. Remaining application data will still be seeded.');

            return;
        }

        DB::transaction(function () use ($email, $password): void {
            $superAdmin = Admin::firstOrCreate(['email' => $email], [
                'name' => 'Super Admin',
                'password' => $password,
                'type' => AdminType::SuperAdmin,
                'status' => AccountStatus::Active,
            ]);

            if ($superAdmin->wasRecentlyCreated) {
                $superAdmin->assignRole('super_admin');
            }
        });
    }
}
