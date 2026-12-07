<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification as SpatieCleanupHasFailedNotification;

class CleanupHasFailedNotification extends SpatieCleanupHasFailedNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        return $this->readableBackupMail(
            'Pembersihan backup gagal',
            'Arsip lama belum berhasil dibersihkan. Pesan error: '.$this->event->exception->getMessage(),
            true,
        );
    }
}
