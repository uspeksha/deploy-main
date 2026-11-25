<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification as SpatieBackupWasSuccessfulNotification;

class BackupWasSuccessfulNotification extends SpatieBackupWasSuccessfulNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        return $this->readableBackupMail(
            'Backup berhasil',
            'File backup sudah dibuat dan disimpan di penyimpanan yang tercantum di bawah.',
        );
    }
}
