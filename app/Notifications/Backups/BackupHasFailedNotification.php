<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification as SpatieBackupHasFailedNotification;

class BackupHasFailedNotification extends SpatieBackupHasFailedNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        $message = $this->event->exception->getMessage();

        if (str_contains($message, 'ListObjectsV2')
            || str_contains($message, 'InvalidArgumentException')
            || str_contains($message, 'non-empty parameter')) {
            $summary = 'File backup tidak dibuat karena konfigurasi penyimpanan S3/R2 belum lengkap. Periksa AWS_BUCKET, AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, dan AWS_ENDPOINT.';
        } else {
            $summary = 'File backup baru tidak berhasil dibuat. Pesan: '.($message !== '' ? $message : 'Koneksi penyimpanan gagal tanpa detail.');
        }

        return $this->readableBackupMail(
            'Backup gagal',
            $summary,
            true,
            false,
        );
    }
}
