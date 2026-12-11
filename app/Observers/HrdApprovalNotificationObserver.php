<?php

namespace App\Observers;

use App\Models\Absensi;
use App\Models\AttendanceCorrection;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HrdApprovalNotificationObserver
{
    public function created(Absensi|AttendanceCorrection $submission): void
    {
        if (! config('hr.mobile_approvals_enabled')) {
            return;
        }

        if ($submission instanceof Absensi) {
            $type = strtolower((string) ($submission->submission_type ?? $submission->tipe));
            $isApprovalRequest = in_array($type, [
                'izin', 'izin_biasa', 'izin_pulang_cepat', 'sakit', 'lembur', 'telat',
                'koreksi lupa absen', 'koreksi_lupa_absen',
                'cuti_tahunan', 'cuti_melahirkan', 'cuti_keguguran', 'cuti_haji',
                'cuti_umroh', 'cuti_menikah', 'cuti_khitanan', 'cuti_baptis',
                'cuti_meninggal', 'change_off', 'unpaid_leave',
            ], true)
                || in_array(strtolower((string) $submission->status), ['izin', 'sakit'], true);

            if (! $isApprovalRequest || $submission->status_approval !== 'pending') {
                return;
            }

            $subjectId = $submission->id;
            $message = 'Ada pengajuan '.($submission->submission_type ?? $submission->tipe ?? $submission->status).' baru dari karyawan.';
            $targetPage = '/hrd/approval-requests';
        } else {
            if ($submission->status !== 'pending') {
                return;
            }

            $subjectId = $submission->id;
            $message = 'Ada pengajuan koreksi absensi baru dari karyawan.';
            $targetPage = '/hrd/approval-requests';
        }

        DB::afterCommit(function () use ($submission, $subjectId, $message, $targetPage): void {
            try {
                $hrdIds = User::query()
                    ->where('role', 'hrd')
                    ->where('is_active', true)
                    ->pluck('id');
            } catch (\Throwable $exception) {
                Log::warning('Gagal mencari penerima notifikasi HRD.', [
                    'submission_id' => $subjectId,
                    'error' => $exception->getMessage(),
                ]);

                return;
            }

            foreach ($hrdIds as $hrdId) {
                try {
                    Notification::query()->create([
                        'user_id' => $hrdId,
                        'title' => 'Pengajuan baru menunggu approval',
                        'message' => $message,
                        'type' => $submission instanceof Absensi
                            ? 'hrd_approval_request'
                            : 'hrd_attendance_correction',
                        'target_page' => $targetPage,
                        'target_id' => $subjectId,
                    ]);
                } catch (\Throwable $exception) {
                    Log::warning('Gagal mengirim notifikasi pengajuan ke HRD.', [
                        'submission_id' => $subjectId,
                        'hrd_user_id' => $hrdId,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        });
    }
}
