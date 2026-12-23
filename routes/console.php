<?php

use App\Models\Absensi;
use App\Services\FaceEnrollmentRetentionService;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// JADWAL AUTO CHECKOUT LUPA ABSEN (Setiap Hari Jam 23:59)
Schedule::call(function () {
    $today = Carbon::today();
    $forgottenAbsences = Absensi::where('status', 'hadir')
        ->whereNull('check_out_at')
        ->whereDate('check_in_at', $today)
        ->get();

    foreach ($forgottenAbsences as $absensi) {
        $updateData = [
            'check_out_at' => $today->copy()->setTime(17, 0, 0),
        ];

        // Hanya tandai untuk organik
        if ($absensi->user && $absensi->user->employment_status === 'organik') {
            $updateData['catatan_admin'] = 'AUTO_CHECKOUT_LUPA_ABSEN';
        }

        $absensi->update($updateData);
    }
})->dailyAt('23:59');

Schedule::command('attendance:notify-alfa-calls')->dailyAt('23:59');
Schedule::call(fn () => app(FaceEnrollmentRetentionService::class)->expirePendingEnrollments())
    ->dailyAt('02:00')
    ->name('expire-pending-face-enrollments')
    ->withoutOverlapping();

// JADWAL BACKUP OTOMATIS (Setiap Hari Jam 12 Malam)
Schedule::command('backup:run')
    ->dailyAt('00:00')
    ->when(fn (): bool => filled(config('filesystems.disks.s3.key'))
        && filled(config('filesystems.disks.s3.secret'))
        && filled(config('filesystems.disks.s3.bucket'))
        && filled(config('filesystems.disks.s3.endpoint')));
// Bersihkan backup lama (Setiap Jam 1 Pagi)
Schedule::command('backup:clean')->dailyAt('01:00');
