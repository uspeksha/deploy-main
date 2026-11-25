<?php

use App\Models\Absensi;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    $this->travelTo(now()->setDate(2026, 11, 16)->startOfDay());
});

it('keeps annual leave unavailable when HR has not recorded a work start date', function () {
    $user = User::factory()->create([
        'employment_type' => 'organik',
        'sisa_cuti' => 12,
        'total_cuti_diambil' => 0,
    ]);

    $user->synchronizeAnnualLeaveBalance();

    expect($user->fresh()->annualLeaveStartDate())->toBeNull()
        ->and($user->fresh()->isEligibleForAnnualLeave())->toBeFalse()
        ->and($user->fresh()->annualLeaveRemaining())->toBe(0);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/user')
        ->assertOk()
        ->assertJsonPath('sisa_cuti', 0)
        ->assertJsonPath('cuti_tahunan_eligible', false)
        ->assertJsonPath('tanggal_mulai_kerja', null);
});

it('grants twelve days on the exact first work anniversary and resets on the calendar year', function () {
    $user = User::factory()->create([
        'employment_type' => 'organik',
        'sisa_cuti' => 0,
        'total_cuti_diambil' => 0,
        'tahun_cuti' => 2026,
    ]);
    $user->employmentHistories()->create([
        'employment_type' => 'organik',
        'start_date' => '2025-11-17',
    ]);

    $user->synchronizeAnnualLeaveBalance();
    expect($user->fresh()->isEligibleForAnnualLeave())->toBeFalse()
        ->and($user->fresh()->sisa_cuti)->toBe(0);

    $this->travelTo(now()->addDay());
    $user->synchronizeAnnualLeaveBalance();
    expect($user->fresh()->isEligibleForAnnualLeave())->toBeTrue()
        ->and($user->fresh()->sisa_cuti)->toBe(12);

    $user->update([
        'sisa_cuti' => 3,
        'total_cuti_diambil' => 9,
        'tahun_cuti' => 2026,
    ]);
    $this->travelTo(now()->addMonth()->startOfYear()->addYear());
    $user->synchronizeAnnualLeaveBalance();

    expect($user->fresh()->sisa_cuti)->toBe(12)
        ->and($user->fresh()->total_cuti_diambil)->toBe(0)
        ->and($user->fresh()->tahun_cuti)->toBe((int) now()->year);
});

it('allows ordinary permission for organic employees without annual leave eligibility', function () {
    $user = User::factory()->create(['employment_type' => 'organik']);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/absensi/izin', [
            'file_bukti' => UploadedFile::fake()->image('bukti.jpg'),
            'keterangan_izin_sakit' => 'Keperluan keluarga',
            'catatan_admin' => 'Pihak Bersangkutan',
            'submission_type' => 'izin_biasa',
            'start_date' => '2026-11-23',
            'end_date' => '2026-11-23',
        ])
        ->assertCreated()
        ->assertJsonPath('success', true);

    $request = Absensi::where('user_id', $user->id)->firstOrFail();
    expect($request->submission_type)->toBe('izin_biasa');
});

it('rejects permission types on the dedicated cuti endpoint', function () {
    $user = User::factory()->create(['employment_type' => 'organik']);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/absensi/cuti', [
            'submission_type' => 'izin_biasa',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    expect(Absensi::where('user_id', $user->id)->exists())->toBeFalse();
});

it('accepts eligible annual leave through the dedicated cuti endpoint', function () {
    $user = User::factory()->create([
        'employment_type' => 'organik',
        'sisa_cuti' => 12,
    ]);
    $user->employmentHistories()->create([
        'employment_type' => 'organik',
        'start_date' => '2025-01-01',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/absensi/cuti', [
            'file_bukti' => UploadedFile::fake()->image('bukti.jpg'),
            'keterangan_izin_sakit' => 'Rencana cuti',
            'catatan_admin' => 'cuti_tahunan',
            'submission_type' => 'cuti_tahunan',
            'start_date' => '2026-11-24',
            'end_date' => '2026-11-24',
        ])
        ->assertCreated()
        ->assertJsonPath('success', true);

    $request = Absensi::where('user_id', $user->id)->firstOrFail();
    expect($request->submission_type)->toBe('cuti_tahunan')
        ->and($request->status)->toBe('izin');
});

it('rejects annual leave for an organic employee who has not completed one year', function () {
    $user = User::factory()->create(['employment_type' => 'organik']);
    $user->employmentHistories()->create([
        'employment_type' => 'organik',
        'start_date' => '2025-11-17',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/absensi/izin', [
            'file_bukti' => UploadedFile::fake()->image('bukti.jpg'),
            'keterangan_izin_sakit' => 'Rencana cuti',
            'catatan_admin' => 'cuti_tahunan',
            'submission_type' => 'cuti_tahunan',
            'start_date' => '2026-11-23',
            'end_date' => '2026-11-23',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    expect(Absensi::where('user_id', $user->id)->exists())->toBeFalse();
});
