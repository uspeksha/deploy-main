<?php

use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\EmployeeSchedule;
use App\Models\JobLevel;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Position;
use App\Models\PositionAllowance;
use App\Models\ReimbursementType;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function hrdForMasterData(): User
{
    return User::factory()->create(['role' => 'hrd']);
}

it('denies access to admin master data for users who are not HRD', function (string $role) {
    $this->actingAs(User::factory()->create(['role' => $role]))
        ->get(route('admin.master-data.index', ['resource' => 'shifts']))
        ->assertForbidden();
})->with(['admin', 'user', 'pkl']);

it('provides supported HR master data while keeping unsupported resources hidden', function () {
    $hrd = hrdForMasterData();

    $this->actingAs($hrd)
        ->get(route('admin.master-data.index', ['resource' => 'shifts']))
        ->assertOk()
        ->assertSee('Shift')
        ->assertSee('Jenis Cuti')
        ->assertSee('Kategori Reimbursement')
        ->assertSee('Tunjangan Jabatan')
        ->assertSee('ui-tabs')
        ->assertDontSee('Cabang')
        ->assertDontSee('Level Jabatan')
        ->assertDontSee('Komponen Payroll')
        ->assertDontSee('Tambah Jabatan')
        ->assertDontSee('Perusahaan')
        ->assertDontSee('Departemen');

    foreach (['companies', 'departments', 'branches', 'job-levels', 'payroll-components', 'positions'] as $resource) {
        $this->get(route('admin.master-data.index', ['resource' => $resource]))->assertNotFound();
        $this->get(route('admin.master-data.create', ['resource' => $resource]))->assertNotFound();
    }

    $this->get(route('admin.master-data.index', ['resource' => 'leave-types']))->assertOk();
    $this->get(route('admin.master-data.index', ['resource' => 'reimbursement-types']))->assertOk();
    $this->get(route('admin.master-data.index', ['resource' => 'position-allowances']))
        ->assertOk()
        ->assertSee('belum dihitung atau ditambahkan ke payroll maupun slip gaji');
});

it('shows placeholder warnings for shifts and leave types', function () {
    $this->actingAs(hrdForMasterData())
        ->get(route('admin.master-data.index', ['resource' => 'shifts']))
        ->assertOk()
        ->assertSee('belum dipakai untuk menghitung keterlambatan');

    $this->get(route('admin.master-data.index', ['resource' => 'leave-types']))
        ->assertOk()
        ->assertSee('Kuota dan status berbayar adalah placeholder kebijakan perusahaan');
});

it('hides the department master-data page', function () {
    $this->actingAs(hrdForMasterData())
        ->get(route('admin.master-data.index', ['resource' => 'departments']))
        ->assertNotFound();
});

it('creates every available kind of HR master data', function () {
    $this->actingAs(hrdForMasterData());
    $this->post(route('admin.master-data.store', ['resource' => 'shifts']), [
        'name' => 'Pagi',
        'start_time' => '08:00',
        'end_time' => '17:00',
        'late_tolerance_min' => 0,
        'is_overnight' => '0',
    ])->assertSessionHas('success');

    $this->post(route('admin.master-data.store', ['resource' => 'leave-types']), [
        'name' => 'Cuti Pengganti',
        'default_quota' => 1,
        'is_paid' => '1',
        'need_attachment' => '1',
    ])->assertSessionHas('success');

    $this->post(route('admin.master-data.store', ['resource' => 'reimbursement-types']), [
        'name' => 'Transportasi',
        'monthly_limit' => 500000,
    ])->assertSessionHas('success');

    $position = Position::factory()->create(['name' => 'Ketua Produksi']);
    $this->post(route('admin.master-data.store', ['resource' => 'position-allowances']), [
        'position_id' => $position->id,
        'amount' => 750000,
    ])->assertSessionHas('success');

    expect(Shift::query()->where('name', 'Pagi')->exists())->toBeTrue()
        ->and(LeaveType::query()->where('name', 'Cuti Pengganti')->value('is_paid'))->toBeTrue()
        ->and(ReimbursementType::query()->where('name', 'Transportasi')->value('monthly_limit'))->toBe(500000)
        ->and(PositionAllowance::query()->where('position_id', $position->id)->value('amount'))->toBe(750000);
});

it('updates position allowance references but does not calculate payroll with them', function () {
    $this->actingAs(hrdForMasterData());
    $position = Position::factory()->create(['name' => 'Kepala Gudang']);
    $allowance = PositionAllowance::query()->create([
        'position_id' => $position->id,
        'amount' => 500000,
    ]);

    $this->get(route('admin.master-data.index', ['resource' => 'position-allowances']))
        ->assertOk()
        ->assertSee('Kepala Gudang')
        ->assertSee('Rp 500.000')
        ->assertSee('belum dihitung atau ditambahkan ke payroll maupun slip gaji');

    $this->put(route('admin.master-data.update', [
        'resource' => 'position-allowances',
        'record' => $allowance->id,
    ]), [
        'position_id' => $position->id,
        'amount' => 650000,
    ])->assertSessionHas('success');

    expect($allowance->fresh()->amount)->toBe(650000);
});

it('hides job level management while preserving levels referenced by positions', function () {
    $level = JobLevel::factory()->create();
    $position = Position::factory()->create(['job_level_id' => $level->id]);

    $this->actingAs(hrdForMasterData())
        ->delete(route('admin.master-data.destroy', ['resource' => 'job-levels', 'record' => $level->id]))
        ->assertNotFound();

    expect(JobLevel::query()->whereKey($level->id)->exists())->toBeTrue()
        ->and($position->fresh()->job_level_id)->toBe($level->id);
});

it('rejects deleting a leave type with an existing leave balance', function () {
    $type = LeaveType::factory()->create();
    LeaveBalance::factory()->create(['leave_type_id' => $type->id]);

    $this->actingAs(hrdForMasterData())
        ->delete(route('admin.master-data.destroy', ['resource' => 'leave-types', 'record' => $type->id]))
        ->assertSessionHas('error');

    expect(LeaveType::query()->whereKey($type->id)->exists())->toBeTrue();
});

it('blocks department master-data CRUD routes while preserving records', function () {
    $parent = Department::factory()->create();
    $child = Department::factory()->create([
        'parent_id' => $parent->id,
    ]);

    $this->actingAs(hrdForMasterData())
        ->get(route('admin.master-data.index', ['resource' => 'departments']))
        ->assertNotFound();
    $this->get(route('admin.master-data.create', ['resource' => 'departments']))->assertNotFound();
    $this->get(route('admin.master-data.edit', [
        'resource' => 'departments',
        'record' => $parent->id,
    ]))->assertNotFound();
    $this->post(route('admin.master-data.store', ['resource' => 'departments']), [
        'name' => 'Departemen Baru',
    ])->assertNotFound();
    $this->put(route('admin.master-data.update', ['resource' => 'departments', 'record' => $parent->id]), [
        'parent_id' => $child->id,
        'name' => $parent->name,
    ])->assertNotFound();
    $this->delete(route('admin.master-data.destroy', ['resource' => 'departments', 'record' => $parent->id]))
        ->assertNotFound();

    expect($parent->fresh()->parent_id)->toBeNull()
        ->and(Department::query()->whereKey($child->id)->exists())->toBeTrue();
});

it('hides department management without deleting department data or relationships', function () {
    $department = Department::factory()->create();
    $position = Position::factory()->create(['department_id' => $department->id]);
    $employee = User::factory()->create([
        'department_id' => $department->id,
        'position_id' => $position->id,
    ]);

    $this->actingAs(hrdForMasterData())
        ->get(route('admin.master-data.index', ['resource' => 'departments']))
        ->assertNotFound();

    expect($department->fresh())->not->toBeNull()
        ->and($position->fresh()->department_id)->toBe($department->id)
        ->and($employee->fresh()->department_id)->toBe($department->id);
});

it('preserves referenced records and blocks management of hidden categories', function () {
    $department = Department::factory()->create();
    $childDepartment = Department::factory()->create([
        'parent_id' => $department->id,
    ]);
    $level = JobLevel::factory()->create();
    $position = Position::factory()->create([
        'department_id' => $department->id,
        'job_level_id' => $level->id,
    ]);
    $employee = User::factory()->create([
        'department_id' => $department->id,
        'position_id' => $position->id,
    ]);
    $shift = Shift::factory()->create();
    EmployeeSchedule::factory()->create([
        'user_id' => $employee->id,
        'shift_id' => $shift->id,
    ]);
    $leaveType = LeaveType::factory()->create();
    LeaveBalance::factory()->create([
        'user_id' => $employee->id,
        'leave_type_id' => $leaveType->id,
    ]);

    $this->actingAs(hrdForMasterData());
    foreach ([
        ['job-levels', $level],
        ['positions', $position],
    ] as [$resource, $record]) {
        $this->delete(route('admin.master-data.destroy', [
            'resource' => $resource,
            'record' => $record->id,
        ]))->assertNotFound();

        expect($record->newQuery()->whereKey($record->id)->exists())->toBeTrue();
    }

    foreach ([
        ['shifts', $shift],
        ['leave-types', $leaveType],
    ] as [$resource, $record]) {
        $this->delete(route('admin.master-data.destroy', [
            'resource' => $resource,
            'record' => $record->id,
        ]))->assertSessionHas('error');

        expect($record->newQuery()->whereKey($record->id)->exists())->toBeTrue();
    }

    expect(Department::query()->whereKey($childDepartment->id)->exists())->toBeTrue()
        ->and(Department::query()->whereKey($department->id)->exists())->toBeTrue();
});

it('records successful master-data deletion in activity logs', function () {
    $type = ReimbursementType::factory()->create();

    $this->actingAs(hrdForMasterData())
        ->delete(route('admin.master-data.destroy', ['resource' => 'reimbursement-types', 'record' => $type->id]))
        ->assertSessionHas('success');

    expect(ReimbursementType::query()->whereKey($type->id)->exists())->toBeFalse()
        ->and(ActivityLog::query()->where('action', 'HR master data deleted')->exists())->toBeTrue();
});

it('renders list, create, and edit forms for every master-data resource', function () {
    $records = [
        'shifts' => Shift::factory()->create(),
        'leave-types' => LeaveType::factory()->create(),
        'reimbursement-types' => ReimbursementType::factory()->create(),
    ];

    $this->actingAs(hrdForMasterData());
    foreach ($records as $resource => $record) {
        $this->get(route('admin.master-data.index', ['resource' => $resource]))->assertOk();
        $this->get(route('admin.master-data.create', ['resource' => $resource]))->assertOk();
        $this->get(route('admin.master-data.edit', [
            'resource' => $resource,
            'record' => $record->id,
        ]))->assertOk();
    }
});

it('validates master-data checkboxes and stores an unchecked boolean as false', function () {
    $this->actingAs(hrdForMasterData())
        ->post(route('admin.master-data.store', ['resource' => 'shifts']), [
            'name' => 'Pagi',
            'start_time' => '08:00',
            'end_time' => '17:00',
            'late_tolerance_min' => 0,
        ])
        ->assertRedirect(route('admin.master-data.index', ['resource' => 'shifts']));

    expect(Shift::query()->where('name', 'Pagi')->firstOrFail()->is_overnight)->toBeFalse();
});
