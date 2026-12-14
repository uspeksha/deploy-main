<?php

use App\Models\Absensi;
use App\Models\ApprovalLog;
use App\Models\AttendanceCorrection;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('denies HRD approval endpoints to employees and other roles', function () {
    $employee = User::factory()->create(['role' => 'user']);
    $absensi = Absensi::factory()->create([
        'user_id' => User::factory()->create()->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);

    Sanctum::actingAs($employee);
    $this->getJson('/api/v1/hrd/approval-requests')->assertForbidden();
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$absensi->id}/decision", [
        'action' => 'approve',
    ])->assertForbidden();
});

it('lists pending leave and correction requests with filters and pending counters', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create(['name' => 'Karyawan A']);
    $leave = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'submission_type' => 'izin_biasa',
        'status_approval' => 'pending',
        'check_in_at' => '2026-11-18 00:00:00',
        'keterangan_izin_sakit' => 'Keperluan keluarga',
    ]);
    $attendance = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'status_approval' => 'approved',
        'check_in_at' => '2026-11-19 08:00:00',
    ]);
    $correction = AttendanceCorrection::factory()->create([
        'user_id' => $employee->id,
        'absensi_id' => $attendance->id,
        'status' => 'pending',
        'requested_check_in' => '2026-11-19 08:15:00',
    ]);

    Sanctum::actingAs($hrd);
    $this->getJson('/api/v1/hrd/approval-requests?status=pending')
        ->assertOk()
        ->assertJsonPath('meta.pending_count', 2)
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['subject_id' => $leave->id])
        ->assertJsonFragment(['subject_id' => $correction->id]);

    $this->getJson('/api/v1/hrd/approval-requests?type=attendance_correction')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subject_type', 'attendance_correction');
});

it('lets HRD approve a leave request and records an audit log and employee notification', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create(['role' => 'user']);
    $request = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'submission_type' => 'izin_biasa',
        'status_approval' => 'pending',
    ]);

    Sanctum::actingAs($hrd);
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$request->id}/decision", [
        'action' => 'approve',
        'note' => 'Sudah diverifikasi.',
    ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.status_before', 'pending')
        ->assertJsonPath('data.status', 'approved');

    expect($request->fresh()->status_approval)->toBe('approved')
        ->and($request->fresh()->hrd_approval_status)->toBe('approved')
        ->and(ApprovalLog::query()
            ->where('subject_type', 'absensi')
            ->where('subject_id', $request->id)
            ->sole()->status_before)->toBe('pending')
        ->and(Notification::query()
            ->where('user_id', $employee->id)
            ->where('target_id', $request->id)
            ->where('type', 'izin_approved')
            ->exists())->toBeTrue();
});

it('allows admin to review HRD requests but not employee requests', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create(['role' => 'user']);
    $hrdRequest = Absensi::factory()->create([
        'user_id' => $hrd->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);
    $employeeRequest = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);

    Sanctum::actingAs($admin);
    $this->getJson('/api/v1/hrd/approval-requests')
        ->assertOk()
        ->assertJsonFragment(['subject_id' => $hrdRequest->id])
        ->assertJsonMissing(['subject_id' => $employeeRequest->id]);
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$hrdRequest->id}/decision", [
        'action' => 'approve',
    ])->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$employeeRequest->id}/decision", [
        'action' => 'approve',
    ])->assertForbidden();
});

it('requires a rejection note and refuses self approval', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create();
    $request = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);

    Sanctum::actingAs($hrd);
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$request->id}/decision", [
        'action' => 'reject',
    ])->assertUnprocessable()->assertJsonValidationErrors('note');

    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$request->id}/decision", [
        'action' => 'reject',
        'note' => 'Bukti tidak cukup.',
    ])->assertOk()->assertJsonPath('data.status', 'rejected');

    $ownRequest = Absensi::factory()->create([
        'user_id' => $hrd->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$ownRequest->id}/decision", [
        'action' => 'approve',
    ])->assertForbidden();

    expect($ownRequest->fresh()->status_approval)->toBe('pending');
});

it('does not process an approval more than once', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create();
    $request = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);

    Sanctum::actingAs($hrd);
    $url = "/api/v1/hrd/approval-requests/absensi/{$request->id}/decision";
    $this->postJson($url, ['action' => 'approve'])->assertOk();
    $this->postJson($url, ['action' => 'approve'])->assertUnprocessable();

    expect(ApprovalLog::query()
        ->where('subject_type', 'absensi')
        ->where('subject_id', $request->id)
        ->count())->toBe(1);
});

it('bulk approves attendance and correction requests', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create();
    $leave = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);
    $attendance = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'check_in_at' => '2026-11-10 09:00:00',
    ]);
    $correction = AttendanceCorrection::factory()->create([
        'user_id' => $employee->id,
        'absensi_id' => $attendance->id,
        'requested_check_in' => '2026-11-10 08:00:00',
        'status' => 'pending',
    ]);

    Sanctum::actingAs($hrd);
    $this->postJson('/api/v1/hrd/approval-requests/bulk-approve', [
        'items' => [
            ['type' => 'absensi', 'id' => $leave->id],
            ['type' => 'attendance_correction', 'id' => $correction->id],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.0.success', true)
        ->assertJsonPath('data.1.success', true);

    expect($leave->fresh()->status_approval)->toBe('approved')
        ->and($correction->fresh()->status)->toBe('approved')
        ->and($attendance->fresh()->check_in_at->toDateTimeString())->toBe('2026-11-10 08:00:00');
});

it('maps legacy approval statuses without rewriting them before a decision', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create();
    $request = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'menunggu',
    ]);

    Sanctum::actingAs($hrd);
    $this->getJson('/api/v1/hrd/approval-requests?status=pending')
        ->assertOk()
        ->assertJsonFragment(['subject_id' => $request->id, 'status' => 'pending']);
    $this->postJson("/api/v1/hrd/approval-requests/absensi/{$request->id}/decision", [
        'action' => 'approve',
    ])
        ->assertOk()
        ->assertJsonPath('data.status_before', 'pending');

    expect($request->fresh()->status_approval)->toBe('approved');
});

it('applies an approved attendance correction while preserving before and after values in audit', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create();
    $attendance = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'hadir',
        'check_in_at' => '2026-11-10 09:00:00',
        'check_out_at' => '2026-11-10 17:00:00',
    ]);
    $correction = AttendanceCorrection::factory()->create([
        'user_id' => $employee->id,
        'absensi_id' => $attendance->id,
        'requested_check_in' => '2026-11-10 08:00:00',
        'requested_check_out' => null,
        'status' => 'pending',
    ]);

    Sanctum::actingAs($hrd);
    $this->postJson("/api/v1/hrd/approval-requests/attendance_correction/{$correction->id}/decision", [
        'action' => 'approve',
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $log = ApprovalLog::query()
        ->where('subject_type', 'attendance_correction')
        ->where('subject_id', $correction->id)
        ->sole();
    expect($attendance->fresh()->check_in_at->toDateTimeString())->toBe('2026-11-10 08:00:00')
        ->and($attendance->fresh()->check_out_at->toDateTimeString())->toBe('2026-11-10 17:00:00')
        ->and($correction->fresh()->approved_by)->toBe($hrd->id)
        ->and($correction->fresh()->approved_at)->not->toBeNull()
        ->and($log->details['before']['check_in_at'])->toContain('09:00:00')
        ->and($log->details['after']['check_in_at'])->toContain('08:00:00');
});

it('allows owners to cancel only their own pending requests without rewriting legacy status', function () {
    $employee = User::factory()->create();
    $otherEmployee = User::factory()->create();
    $request = Absensi::factory()->create([
        'user_id' => $employee->id,
        'status' => 'izin',
        'tipe' => 'izin',
        'status_approval' => 'pending',
    ]);

    Sanctum::actingAs($otherEmployee);
    $this->postJson("/api/v1/my/approval-requests/absensi/{$request->id}/cancel")
        ->assertNotFound();

    Sanctum::actingAs($employee);
    $this->postJson("/api/v1/my/approval-requests/absensi/{$request->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect($request->fresh()->status_approval)->toBe('pending')
        ->and($request->fresh()->hrd_approval_status)->toBe('cancelled')
        ->and(ApprovalLog::query()
            ->where('subject_id', $request->id)
            ->where('action', 'cancelled')
            ->exists())->toBeTrue();
});

it('notifies HRD when an employee submits an attendance correction', function () {
    $hrd = User::factory()->create(['role' => 'hrd']);
    $employee = User::factory()->create(['role' => 'user']);
    $attendance = Absensi::factory()->create(['user_id' => $employee->id]);

    Sanctum::actingAs($employee);
    $this->postJson('/api/v1/attendance-corrections', [
        'absensi_id' => $attendance->id,
        'requested_check_in' => '2026-11-12 08:00:00',
        'reason' => 'Lupa melakukan clock in.',
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending');

    expect(Notification::query()
        ->where('user_id', $hrd->id)
        ->where('type', 'hrd_attendance_correction')
        ->exists())->toBeTrue();
});
