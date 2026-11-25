<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification as SpatieBackupHasFailedNotification;

class BackupHasFailedNotification extends SpatieBackupHasFailedNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        return $this->readableBackupMail(
            'Backup gagal',
            'File backup baru tidak berhasil dibuat. Periksa pesan error berikut: '.$this->event->exception->getMessage(),
            true,
            false,
        );
    }
}
