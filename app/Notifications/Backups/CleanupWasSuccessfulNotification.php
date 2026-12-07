<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification as SpatieCleanupWasSuccessfulNotification;

class CleanupWasSuccessfulNotification extends SpatieCleanupWasSuccessfulNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        return $this->readableBackupMail(
            'Pembersihan backup berhasil',
            'Pembersihan arsip lama selesai. Arsip yang masih tersimpan ditampilkan di bawah.',
        );
    }
}
