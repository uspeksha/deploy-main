<?php

use App\Models\Holiday;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

function employeeManagementUser(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'user',
        'registration_status' => 'approved',
        'is_active' => true,
        'phone' => '081234567890',
        'address' => 'Jl. Merdeka No. 1',
        'employment_type' => 'organik',
        'work_location' => 'office',
        'nik' => '1234567890123456',
        'bank_name' => 'BCA',
        'bank_account_number' => '1234567890',
        'bank_account_name' => 'Nama Karyawan',
    ], $overrides));
}

it('shows employee data in the HRD page data employees section', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser();
    $inactiveEmployee = employeeManagementUser([
        'name' => 'Karyawan Nonaktif',
        'email' => 'nonaktif@example.com',
        'id_karyawan' => 'EMP-INACTIVE',
        'is_active' => false,
    ]);

    $this->actingAs($hrd)
        ->get(route('admin.employees.index'))
        ->assertRedirect(route('admin.absensi.approval.hrd', ['section' => 'employees']));

    $this->get(route('admin.employees.edit', [
        'user' => $employee,
        'employee_type' => 'organik',
        'employee_status' => 'active',
        'employee_search' => $employee->name,
        'employee_page' => 2,
    ]))
        ->assertOk()
        ->assertSee('Kembali ke Data Karyawan')
        ->assertSee(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'organik',
            'employee_status' => 'active',
            'employee_search' => $employee->name,
            'employee_page' => 2,
        ]));

    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'organik',
    ]))
        ->assertOk()
        ->assertSee('Data Karyawan')
        ->assertSee($employee->name)
        ->assertSee($employee->email)
        ->assertSee('Aktif')
        ->assertSee('bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-800', false)
        ->assertSee($inactiveEmployee->name)
        ->assertSee('Nonaktif')
        ->assertSee('bg-rose-100 px-2.5 py-1 text-xs font-semibold text-rose-800', false)
        ->assertSee('data-employee-actions', false)
        ->assertSee('grid-template-columns: 8rem 9rem; justify-content: end; align-items: start', false)
        ->assertSee('ui-button-danger h-10 w-full !px-3 !py-2 cursor-not-allowed', false)
        ->assertDontSee('opacity-50', false)
        ->assertSee('Hapus permanen')
        ->assertSee('Nonaktifkan dulu untuk menghapus')
        ->assertSee('Buat akun karyawan');

    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'organik',
        'employee_status' => 'inactive',
    ]))
        ->assertOk()
        ->assertSee($inactiveEmployee->name)
        ->assertSee('Hapus permanen');

    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'organik',
        'employee_status' => 'active',
    ]))
        ->assertOk()
        ->assertSee($employee->name)
        ->assertDontSee($inactiveEmployee->name);
});

it('separates weekly and monthly employees while retaining status filters', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $weeklyEmployee = employeeManagementUser([
        'name' => 'Karyawan Mingguan',
        'employment_type' => 'freelance',
    ]);
    $inactiveWeeklyEmployee = employeeManagementUser([
        'name' => 'Mingguan Nonaktif',
        'employment_type' => 'freelance',
        'is_active' => false,
    ]);
    $monthlyEmployee = employeeManagementUser([
        'name' => 'Karyawan Bulanan',
        'employment_type' => 'organik',
    ]);

    $this->actingAs($hrd)
        ->get(route('admin.absensi.approval.hrd', ['section' => 'employees']))
        ->assertOk()
        ->assertSee('Mingguan (2)')
        ->assertSee('Bulanan (1)')
        ->assertSee('Karyawan Mingguan')
        ->assertDontSee('Karyawan Bulanan')
        ->assertSee('Mingguan Nonaktif');

    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'organik',
    ]))
        ->assertOk()
        ->assertSee('Karyawan Bulanan')
        ->assertDontSee('Karyawan Mingguan')
        ->assertDontSee('Mingguan Nonaktif');

    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'freelance',
        'employee_status' => 'active',
    ]))
        ->assertOk()
        ->assertSee('Karyawan Mingguan')
        ->assertDontSee('Mingguan Nonaktif')
        ->assertDontSee('Karyawan Bulanan')
        ->assertSee('Mingguan (1)')
        ->assertSee('Bulanan (1)');

    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'freelance',
        'employee_status' => 'inactive',
    ]))
        ->assertOk()
        ->assertSee('Mingguan Nonaktif')
        ->assertDontSee('Karyawan Mingguan')
        ->assertDontSee('Karyawan Bulanan')
        ->assertSee('Mingguan (1)')
        ->assertSee('Bulanan (0)');
});

it('opens a private employee detail page with the saved personal and work information', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser([
        'name' => 'Karyawan Detail',
        'email' => 'detail@example.com',
        'id_karyawan' => 'EMP-DETAIL',
        'departemen' => 'Operasional',
        'profile_photo_path' => 'profile-photos/karyawan-detail.jpg',
    ]);
    $employee->profile()->create([
        'birth_date' => '1990-05-12',
        'npwp' => '12.345.678.9-012.000',
    ]);
    $employee->employmentHistories()->create([
        'employment_type' => 'organik',
        'start_date' => '2020-03-16',
        'note' => 'Mulai bekerja di cabang utama.',
    ]);

    $this->actingAs($hrd)
        ->get(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'organik',
        ]))
        ->assertOk()
        ->assertSee(route('admin.employees.show', [
            'user' => $employee,
            'section' => 'employees',
            'employee_type' => 'organik',
        ]))
        ->assertSee('Detail', false);

    $this->get(route('admin.employees.show', $employee))
        ->assertOk()
        ->assertSee('Detail Karyawan')
        ->assertSee('Karyawan Detail')
        ->assertSee('h-[3.75rem] w-[3rem]', false)
        ->assertSee('EMP-DETAIL')
        ->assertSee('Telepon')
        ->assertSee('Email')
        ->assertSee('1234567890123456')
        ->assertSee('081234567890')
        ->assertSee('Jl. Merdeka No. 1')
        ->assertSee('12/05/1990')
        ->assertSee('16/03/2020')
        ->assertSee('Mulai bekerja di cabang utama.')
        ->assertSee('NPWP')
        ->assertSee('12.345.678.9-012.000')
        ->assertSee('Informasi pekerjaan')
        ->assertSee('bg-emerald-100 text-emerald-800', false)
        ->assertSee(route('admin.employees.edit', $employee), false);

    $inactiveEmployee = employeeManagementUser([
        'name' => 'Karyawan Detail Nonaktif',
        'is_active' => false,
    ]);

    $this->get(route('admin.employees.show', $inactiveEmployee))
        ->assertOk()
        ->assertSee('Nonaktif')
        ->assertSee('bg-rose-100 text-rose-800', false);

    $this->actingAs(User::factory()->create(['role' => 'admin']))
        ->get(route('admin.employees.show', $employee))
        ->assertForbidden();
});

it('shows employee profile photos in the HRD employee list', function () {
    Storage::fake('public');
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser([
        'name' => 'Karyawan Dengan Foto',
        'profile_photo_path' => 'profile-photos/employee.jpg',
    ]);
    Storage::disk('public')->put($employee->profile_photo_path, 'test image');

    $this->actingAs($hrd)
        ->get(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'organik',
        ]))
        ->assertOk()
        ->assertSee(route('admin.storage.file', ['path' => $employee->profile_photo_path]), false)
        ->assertSee('alt="Foto profil Karyawan Dengan Foto"', false);
});

it('shows the signed-in admin profile photo in the web sidebar', function () {
    Storage::fake('public');
    $photoPath = 'profile-photos/hrd-sidebar.jpg';
    Storage::disk('public')->put($photoPath, 'test image');
    $hrd = User::factory()->create([
        'role' => 'hrd',
        'profile_photo_path' => $photoPath,
    ]);

    $this->actingAs($hrd)
        ->get(route('admin.absensi.approval.hrd', ['section' => 'employees']))
        ->assertOk()
        ->assertSee(route('admin.storage.file', ['path' => $photoPath]), false)
        ->assertSee('alt="Foto profil '.$hrd->name.'"', false);
});

it('lets HRD edit employee details and reactivate a deactivated employee', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser(['is_active' => false]);

    $this->actingAs($hrd)
        ->get(route('admin.employees.edit', [
            'user' => $employee,
            'employee_type' => 'organik',
            'employee_status' => 'inactive',
            'employee_search' => $employee->name,
            'employee_page' => 2,
        ]))
        ->assertOk()
        ->assertSee($employee->email)
        ->assertSee(route('admin.employees.update', [
            'user' => $employee,
            'section' => 'employees',
            'employee_type' => 'organik',
            'employee_status' => 'inactive',
            'employee_search' => $employee->name,
            'employee_page' => 2,
        ]))
        ->assertDontSee('name="profile_photo"', false);

    $this->put(route('admin.employees.update', [
        'user' => $employee,
        'section' => 'employees',
        'employee_type' => 'organik',
        'employee_status' => 'inactive',
        'employee_search' => $employee->name,
        'employee_page' => 2,
    ]), [
        'name' => 'Nama Diperbarui',
        'email' => strtoupper($employee->email),
        'id_karyawan' => 'EMP-UPDATED',
        'phone' => '081111111111',
        'address' => 'Alamat baru',
        'departemen' => 'Operasional',
        'employment_type' => 'organik',
        'work_location' => 'produksi',
        'nik' => '1234567890123456',
        'bank_name' => 'BRI',
        'bank_account_number' => '999888777',
        'bank_account_name' => 'Nama Diperbarui',
    ])->assertRedirect(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'organik',
        'employee_status' => 'inactive',
        'employee_search' => $employee->name,
        'employee_page' => 2,
    ]));

    expect($employee->fresh()->name)->toBe('Nama Diperbarui')
        ->and($employee->fresh()->email)->toBe(strtolower($employee->email))
        ->and($employee->fresh()->id_karyawan)->toBe('EMP-UPDATED')
        ->and($employee->fresh()->phone)->toBe('081111111111')
        ->and($employee->fresh()->bank_name)->toBe('BRI')
        ->and($employee->fresh()->is_active)->toBeFalse();

    $this->patch(route('admin.employees.activate', [
        'user' => $employee,
        'section' => 'employees',
        'employee_status' => 'inactive',
        'employee_search' => 'Nama Diperbarui',
        'employee_page' => 2,
    ]))
        ->assertRedirect(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'freelance',
            'employee_status' => 'inactive',
            'employee_search' => 'Nama Diperbarui',
            'employee_page' => 2,
        ]))
        ->assertSessionHas('success');

    expect($employee->fresh()->is_active)->toBeTrue();
});

it('allows HRD to assign HRD app access to an active approved employee', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser();
    $employee->createToken('mobile');

    $this->actingAs($hrd)
        ->get(route('admin.employees.edit', $employee))
        ->assertOk()
        ->assertSee('Akses aplikasi')
        ->assertSee('Departemen HRD saja tidak otomatis memberi akses persetujuan.')
        ->assertSee(route('admin.employees.role.update', $employee), false);

    $this->patch(route('admin.employees.role.update', $employee), [
        'role' => 'hrd',
    ])->assertRedirect(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'freelance',
    ]))->assertSessionHas('success');

    expect($employee->fresh()->role)->toBe('hrd')
        ->and($employee->tokens()->count())->toBe(0);
});

it('prevents non-HRD users, existing HRD accounts, and inactive employees from receiving HRD access', function () {
    $employee = employeeManagementUser();
    $admin = User::factory()->create(['role' => 'admin']);

    $this->actingAs($admin)
        ->patch(route('admin.employees.role.update', $employee), ['role' => 'hrd'])
        ->assertForbidden();
    expect($employee->fresh()->role)->toBe('user');

    $hrd = User::factory()->create(['role' => 'hrd']);
    $this->actingAs($hrd)
        ->patch(route('admin.employees.role.update', $hrd), ['role' => 'hrd'])
        ->assertNotFound();
    expect($hrd->fresh()->role)->toBe('hrd');

    $inactiveEmployee = employeeManagementUser(['is_active' => false]);
    $this->patch(route('admin.employees.role.update', $inactiveEmployee), ['role' => 'hrd'])
        ->assertRedirect(route('admin.employees.edit', [
            'user' => $inactiveEmployee,
            'section' => 'employees',
            'employee_type' => 'freelance',
        ]))
        ->assertSessionHas('error');
    expect($inactiveEmployee->fresh()->role)->toBe('user');
});

it('rejects unsupported application roles when assigning employee access', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser();

    $this->actingAs($hrd)
        ->patch(route('admin.employees.role.update', $employee), ['role' => 'admin'])
        ->assertSessionHasErrors('role');

    expect($employee->fresh()->role)->toBe('user');
});

it('deactivates without deleting employee data or attendance history', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser();
    $token = $employee->createToken('test-device');

    $this->actingAs($hrd)
        ->delete(route('admin.employees.deactivate', [
            'user' => $employee,
            'section' => 'employees',
            'employee_type' => 'freelance',
            'employee_status' => 'all',
            'employee_search' => $employee->name,
            'employee_page' => 3,
        ]))
        ->assertRedirect(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'freelance',
            'employee_status' => 'all',
            'employee_search' => $employee->name,
            'employee_page' => 3,
        ]))
        ->assertSessionHas('success');

    expect($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->is_active)->toBeFalse()
        ->and($employee->fresh()->email)->toBe($employee->email)
        ->and($employee->tokens()->count())->toBe(1);

    $this->postJson('/api/v1/login', [
        'email' => $employee->email,
        'password' => 'password',
    ])->assertForbidden()
        ->assertJsonPath('message', 'Maaf, akun Anda sudah dinonaktifkan dan tidak dapat melakukan absensi. Silakan hubungi HRD jika merasa ini keliru.');

    Holiday::create([
        'holiday_date' => today()->toDateString(),
        'name' => 'Hari Libur Uji',
        'is_national' => true,
    ]);

    $this->withToken($token->plainTextToken)
        ->postJson('/api/v1/absensi/masuk')
        ->assertForbidden()
        ->assertJsonPath('message', 'Maaf, akun Anda sudah dinonaktifkan dan tidak dapat melakukan absensi. Silakan hubungi HRD jika merasa ini keliru.');

    expect(DB::table('absensis')->where('user_id', $employee->id)->exists())->toBeFalse();

    $this->actingAs($employee->fresh())
        ->get('/profile')
        ->assertRedirect(route('login'));

    $this->actingAs($hrd)
        ->patch(route('admin.employees.activate', [
            'user' => $employee,
            'section' => 'employees',
        ]))
        ->assertRedirect(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'freelance',
        ]))
        ->assertSessionHas('success');

    expect($employee->fresh()->is_active)->toBeTrue()
        ->and($employee->tokens()->count())->toBe(0);

    Auth::forgetGuards();
    $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/user')
        ->assertUnauthorized();
});

it('permanently deletes inactive employees and their attendance and payroll history', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser(['is_active' => false]);
    $employee->salaryRates()->create([
        'daily_rate' => 135000,
        'effective_at' => now()->subDay(),
        'recorded_by' => $hrd->id,
    ]);

    $attendanceId = DB::table('absensis')->insertGetId([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'check_in_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $periodId = DB::table('payroll_periods')->insertGetId([
        'year' => now()->year,
        'month' => now()->month,
        'period_number' => 1,
        'start_date' => now()->startOfMonth()->toDateString(),
        'end_date' => now()->endOfMonth()->toDateString(),
        'status' => 'draft',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $payrollItemId = DB::table('payroll_items')->insertGetId([
        'payroll_period_id' => $periodId,
        'user_id' => $employee->id,
        'employee_name' => $employee->name,
        'employment_type' => 'organik',
        'daily_rate' => 150000,
        'gross_pay' => 150000,
        'net_pay' => 150000,
        'attendance_snapshot' => json_encode([]),
        'slip_number' => 'TEST-'.$employee->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('payroll_lateness_details')->insert([
        'payroll_item_id' => $payrollItemId,
        'attendance_id' => $attendanceId,
        'work_date' => now()->toDateString(),
        'late_minutes' => 15,
        'penalty_blocks' => 1,
        'deduction_amount' => 1000,
        'lateness_source' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $employee->createToken('test-device');

    $this->actingAs($hrd)
        ->delete(route('admin.employees.destroy', $employee))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(User::find($employee->id))->toBeNull()
        ->and(DB::table('absensis')->where('id', $attendanceId)->exists())->toBeFalse()
        ->and(DB::table('payroll_items')->where('id', $payrollItemId)->exists())->toBeFalse()
        ->and(DB::table('payroll_lateness_details')->where('payroll_item_id', $payrollItemId)->exists())->toBeFalse()
        ->and(DB::table('employee_salary_rates')->where('user_id', $employee->id)->exists())->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $employee->id)->exists())->toBeFalse();
});

it('requires an employee to be deactivated before permanent deletion', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser();

    $this->actingAs($hrd)
        ->delete(route('admin.employees.destroy', $employee))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect($employee->fresh())->not->toBeNull()
        ->and($employee->fresh()->is_active)->toBeTrue();
});

it('shows the employee selected profile photo in the HRD list', function () {
    Storage::fake('public');
    $hrd = User::factory()->create(['role' => 'hrd']);
    $oldPhotoPath = 'profile-photos/old-photo.jpg';
    Storage::disk('public')->put($oldPhotoPath, 'old photo');
    $employee = employeeManagementUser(['profile_photo_path' => $oldPhotoPath]);

    Sanctum::actingAs($employee);
    $this->postJson('/api/v1/user/profile', [
        'profile_photo' => UploadedFile::fake()->image('profile.jpg'),
    ])->assertOk()
        ->assertJsonPath('message', 'Profil berhasil diperbarui.');

    $newPhotoPath = $employee->fresh()->profile_photo_path;
    expect($newPhotoPath)->not->toBe($oldPhotoPath);
    expect($employee->fresh()->name)->toBe($employee->name)
        ->and($employee->fresh()->id_karyawan)->toBe($employee->id_karyawan)
        ->and($employee->fresh()->departemen)->toBe($employee->departemen);
    $photoUrl = route('profile-photos.show', ['filename' => basename($newPhotoPath)]);
    expect($employee->fresh()->profile_photo_url)->toBe($photoUrl);
    Storage::disk('public')->assertExists($newPhotoPath);
    Storage::disk('public')->assertMissing($oldPhotoPath);

    $this->get($photoUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg');

    Auth::forgetGuards();
    Auth::shouldUse('web');
    $this->postJson('/api/v1/login', [
        'email' => $employee->email,
        'password' => 'password',
    ])->assertOk()
        ->assertJsonPath('user.profile_photo_url', $photoUrl);

    $this->actingAs($hrd);
    $this->get(route('admin.absensi.approval.hrd', [
        'section' => 'employees',
        'employee_type' => 'organik',
    ]))
        ->assertOk()
        ->assertSee(route('admin.storage.file', ['path' => $newPhotoPath]), false);

    Sanctum::actingAs($employee->fresh());
    $this->getJson('/api/v1/user')
        ->assertOk()
        ->assertJsonPath('profile_photo_path', $newPhotoPath)
        ->assertJsonPath('profile_photo_url', $photoUrl);

    $this->getJson('/api/v1/user/profile')
        ->assertOk()
        ->assertJsonPath('profile_photo_url', $photoUrl);
});

it('records freelance rate changes from the employee edit form', function () {
    $this->travelTo(now()->setTime(10, 30));

    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser([
        'employment_type' => 'freelance',
        'id_karyawan' => 'FL-EDIT-01',
    ]);
    $employee->salaryRates()->create([
        'daily_rate' => 135000,
        'effective_at' => now()->subDay(),
        'recorded_by' => $hrd->id,
    ]);
    $effectiveAt = now()->format('Y-m-d\TH:i');

    $this->actingAs($hrd)
        ->put(route('admin.employees.update', $employee), [
            'name' => $employee->name,
            'email' => $employee->email,
            'id_karyawan' => $employee->id_karyawan,
            'phone' => $employee->phone,
            'address' => $employee->address,
            'departemen' => $employee->departemen ?? 'Operasional',
            'employment_type' => 'freelance',
            'work_location' => 'office',
            'nik' => $employee->nik,
            'bank_name' => 'BCA',
            'bank_account_number' => $employee->bank_account_number,
            'bank_account_name' => $employee->bank_account_name,
            'daily_rate' => 150000,
            'effective_at' => $effectiveAt,
        ])
        ->assertRedirect(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'freelance',
        ]));

    $this->travelTo(now()->addSecond());
    $this->put(route('admin.employees.update', $employee), [
        'name' => $employee->name,
        'email' => $employee->email,
        'id_karyawan' => $employee->id_karyawan,
        'phone' => $employee->phone,
        'address' => $employee->address,
        'departemen' => 'Operasional',
        'employment_type' => 'freelance',
        'work_location' => 'office',
        'nik' => $employee->nik,
        'bank_name' => 'BCA',
        'bank_account_number' => $employee->bank_account_number,
        'bank_account_name' => $employee->bank_account_name,
        'daily_rate' => 160000,
    ])
        ->assertRedirect(route('admin.absensi.approval.hrd', [
            'section' => 'employees',
            'employee_type' => 'freelance',
        ]));

    expect($employee->salaryRates()->count())->toBe(3)
        ->and($employee->dailyRateAt())->toBe(160000)
        ->and($employee->salaryRates()->orderByDesc('id')->value('effective_at'))
        ->toEqual(now());
});

it('makes a freelance rate entered in the edit form effective immediately', function () {
    $this->travelTo(now()->setTime(10, 30));

    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser([
        'employment_type' => 'freelance',
        'id_karyawan' => 'FL-EDIT-NOW',
    ]);
    $employee->salaryRates()->create([
        'daily_rate' => 99971,
        'effective_at' => now()->subDay(),
        'recorded_by' => $hrd->id,
    ]);
    $effectiveAt = now()->format('Y-m-d\TH:i');

    $this->actingAs($hrd)
        ->get(route('admin.employees.edit', $employee))
        ->assertOk()
        ->assertSee('value="'.$effectiveAt.'"', false);

    $this->put(route('admin.employees.update', $employee), [
        'name' => $employee->name,
        'email' => $employee->email,
        'id_karyawan' => $employee->id_karyawan,
        'phone' => $employee->phone,
        'address' => $employee->address,
        'departemen' => $employee->departemen ?? 'Operasional',
        'employment_type' => 'freelance',
        'work_location' => 'office',
        'nik' => $employee->nik,
        'bank_name' => 'BCA',
        'bank_account_number' => $employee->bank_account_number,
        'bank_account_name' => $employee->bank_account_name,
        'daily_rate' => 100000,
        'effective_at' => $effectiveAt,
    ])->assertRedirect();

    expect($employee->dailyRateAt(now()))->toBe(100000)
        ->and($employee->salaryRates()->latest('effective_at')->value('daily_rate'))->toBe(100000);
});

it('records verified start dates when an employee changes employment type', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = employeeManagementUser();
    $employee->employmentHistories()->create([
        'employment_type' => 'organik',
        'start_date' => '2024-01-01',
    ]);

    $payload = [
        'name' => $employee->name,
        'email' => $employee->email,
        'id_karyawan' => $employee->id_karyawan,
        'phone' => $employee->phone,
        'address' => $employee->address,
        'departemen' => $employee->departemen ?? 'Operasional',
        'employment_type' => 'freelance',
        'work_location' => 'office',
        'nik' => $employee->nik,
        'bank_name' => 'BCA',
        'bank_account_number' => $employee->bank_account_number,
        'bank_account_name' => $employee->bank_account_name,
        'daily_rate' => 135000,
        'effective_at' => now()->addDay()->format('Y-m-d\TH:i'),
    ];

    $this->actingAs($hrd)
        ->put(route('admin.employees.update', $employee), $payload)
        ->assertSessionHasErrors('employment_start_date');
    expect($employee->fresh()->employment_type)->toBe('organik');

    $firstChangeDate = today()->subDays(30)->toDateString();
    $this->put(route('admin.employees.update', $employee), $payload + [
        'employment_start_date' => $firstChangeDate,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $previousHistory = $employee->employmentHistories()
        ->where('employment_type', 'organik')
        ->firstOrFail();
    expect($previousHistory->end_date->toDateString())
        ->toBe(today()->subDays(31)->toDateString())
        ->and($employee->fresh()->employment_type)->toBe('freelance')
        ->and($employee->fresh()->annualLeaveStartDate())->toBeNull();

    $secondChangeDate = today()->subDays(10)->toDateString();
    $payload['employment_type'] = 'organik';
    unset($payload['daily_rate'], $payload['effective_at']);
    $payload['employment_start_date'] = $secondChangeDate;
    $this->put(route('admin.employees.update', $employee), $payload)->assertRedirect();

    expect($employee->fresh()->annualLeaveStartDate()?->toDateString())
        ->toBe($secondChangeDate)
        ->and($employee->fresh()->isEligibleForAnnualLeave())->toBeFalse();
});

it('restricts employee management to HRD and rejects unsupported bank names', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $employee = employeeManagementUser();

    $this->actingAs($admin)
        ->get(route('admin.employees.index'))
        ->assertForbidden();

    $hrd = User::factory()->create(['role' => 'hrd']);
    $this->actingAs($hrd)
        ->put(route('admin.employees.update', $employee), [
            'name' => $employee->name,
            'email' => $employee->email,
            'id_karyawan' => $employee->id_karyawan,
            'phone' => $employee->phone,
            'address' => $employee->address,
            'departemen' => $employee->departemen,
            'employment_type' => 'organik',
            'work_location' => 'office',
            'nik' => $employee->nik,
            'bank_name' => 'Mandiri',
            'bank_account_number' => $employee->bank_account_number,
            'bank_account_name' => $employee->bank_account_name,
        ])
        ->assertSessionHasErrors('bank_name')
        ->assertSessionHas('_old_input', fn (array $input) => ! array_key_exists('nik', $input)
            && ! array_key_exists('phone', $input)
            && ! array_key_exists('address', $input)
            && ! array_key_exists('bank_name', $input)
            && ! array_key_exists('bank_account_number', $input)
            && ! array_key_exists('bank_account_name', $input)
        );
});
