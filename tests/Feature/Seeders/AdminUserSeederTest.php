<?php

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Support\Facades\Hash;

it('creates the initial HRD login only with explicitly configured credentials', function () {
    config([
        'services.hrd_admin.email' => 'hrd-test@example.com',
        'services.hrd_admin.password' => 'unique-test-password',
    ]);

    $this->seed(AdminUserSeeder::class);

    $hrd = User::where('email', 'hrd-test@example.com')->firstOrFail();

    expect($hrd->name)->toBe('HRD Manager')
        ->and($hrd->role)->toBe('hrd')
        ->and($hrd->is_admin)->toBeTrue()
        ->and(Hash::check('unique-test-password', $hrd->password))->toBeTrue();
});

it('chooses the next unused employee id for a new HRD login', function () {
    config([
        'services.hrd_admin.email' => 'another-hrd@example.com',
        'services.hrd_admin.password' => 'unique-test-password',
    ]);

    User::factory()->create(['id_karyawan' => 'HRD001']);

    $this->seed(AdminUserSeeder::class);

    expect(User::where('email', 'another-hrd@example.com')->value('id_karyawan'))
        ->toBe('HRD002');
});

it('does not overwrite an existing HRD login when the seeder is rerun', function () {
    config([
        'services.hrd_admin.email' => 'existing-hrd@example.com',
        'services.hrd_admin.password' => null,
    ]);
    $existing = User::factory()->create([
        'email' => 'existing-hrd@example.com',
        'name' => 'HRD Updated in Admin',
        'password' => Hash::make('existing-password'),
        'role' => 'hrd',
    ]);

    $this->seed(AdminUserSeeder::class);

    expect($existing->fresh()->name)->toBe('HRD Updated in Admin')
        ->and(Hash::check('existing-password', $existing->fresh()->password))->toBeTrue()
        ->and(User::where('email', 'existing-hrd@example.com')->count())->toBe(1);
});

it('prompts securely for HRD credentials when they are not configured', function () {
    config([
        'services.hrd_admin.email' => null,
        'services.hrd_admin.password' => null,
    ]);

    $this->artisan('db:seed', [
        '--class' => AdminUserSeeder::class,
        '--force' => true,
    ])
        ->expectsQuestion('HRD account email', 'prompted-hrd@example.com')
        ->expectsQuestion('HRD account password', 'unique-prompted-password')
        ->expectsQuestion('Confirm HRD account password', 'unique-prompted-password')
        ->assertExitCode(0);

    $hrd = User::where('email', 'prompted-hrd@example.com')->firstOrFail();

    expect(Hash::check('unique-prompted-password', $hrd->password))->toBeTrue();
});

it('requires explicit bootstrap credentials before creating an HRD login', function () {
    config([
        'services.hrd_admin.email' => null,
        'services.hrd_admin.password' => null,
    ]);

    expect(fn () => (new AdminUserSeeder)->run())
        ->toThrow(RuntimeException::class, 'Set HRD_ADMIN_EMAIL');
});
