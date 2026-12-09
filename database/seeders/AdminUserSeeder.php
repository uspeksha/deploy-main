<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('services.hrd_admin.email');
        if (! is_string($email) || trim($email) === '') {
            if (! isset($this->command)) {
                throw new RuntimeException('Set HRD_ADMIN_EMAIL or run this seeder interactively.');
            }

            $email = $this->command->ask('HRD account email');
        }

        $email = is_string($email) ? trim($email) : '';
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid HRD_ADMIN_EMAIL is required.');
        }

        if (User::where('email', $email)->exists()) {
            return;
        }

        $password = config('services.hrd_admin.password');
        if (! is_string($password) || $password === '') {
            if (! isset($this->command)) {
                throw new RuntimeException('Set HRD_ADMIN_PASSWORD or run this seeder interactively.');
            }

            $password = $this->command->secret('HRD account password');
            $confirmation = $this->command->secret('Confirm HRD account password');
            if (! is_string($password) || $password !== $confirmation) {
                throw new RuntimeException('The HRD account passwords did not match.');
            }
        }

        if (strlen($password) < 12) {
            throw new RuntimeException('HRD_ADMIN_PASSWORD must be at least 12 characters.');
        }

        $employeeNumber = 1;
        do {
            $employeeId = sprintf('HRD%03d', $employeeNumber++);
        } while (User::where('id_karyawan', $employeeId)->exists());

        User::create([
            'name' => 'HRD Manager',
            'email' => $email,
            'role' => 'hrd',
            'is_admin' => true,
            'id_karyawan' => $employeeId,
            'departemen' => 'HRD',
            'employment_type' => 'organik',
            'password' => Hash::make($password),
            'registration_status' => 'approved',
            'is_active' => true,
        ]);
    }
}
