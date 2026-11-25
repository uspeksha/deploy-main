<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification as SpatieHealthyBackupWasFoundNotification;

class HealthyBackupWasFoundNotification extends SpatieHealthyBackupWasFoundNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        return $this->readableBackupMail(
            'Pemeriksaan backup: sehat',
            'Backup terbaru tersedia dan lolos pemeriksaan.',
        );
    }
}
