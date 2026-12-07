<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification as SpatieUnhealthyBackupWasFoundNotification;

class UnhealthyBackupWasFoundNotification extends SpatieUnhealthyBackupWasFoundNotification
{
    use BuildsReadableBackupMail;

    public function toMail(): MailMessage
    {
        return $this->readableBackupMail(
            'Pemeriksaan backup: perlu tindakan',
            'Pemeriksaan menemukan masalah: '.$this->problemDescription(),
            true,
        );
    }
}
