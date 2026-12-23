<?php

namespace App\Services;

use App\Models\FaceEnrollment;

class FaceEnrollmentRetentionService
{
    public function expirePendingEnrollments(): int
    {
        $expiredCount = 0;

        FaceEnrollment::query()
            ->where('status', 'pending')
            ->chunkById(100, function ($enrollments) use (&$expiredCount): void {
                foreach ($enrollments as $enrollment) {
                    $expiredCount += $this->expireIfStale($enrollment) ? 1 : 0;
                }
            });

        return $expiredCount;
    }

    public function expireIfStale(FaceEnrollment $enrollment): bool
    {
        if ($enrollment->status !== 'pending'
            || ! $enrollment->submitted_at
            || $enrollment->submitted_at->gt(now()->subDays((int) config('face_verification.pending_photo_expiry_days')))) {
            return false;
        }

        $enrollment->update([
            'status' => 'expired',
            'template' => null,
            'photo_ciphertext' => null,
            'photo_mime' => null,
        ]);

        return true;
    }
}
