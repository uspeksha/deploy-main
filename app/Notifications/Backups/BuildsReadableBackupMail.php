<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Helpers\Format;

trait BuildsReadableBackupMail
{
    protected function readableBackupMail(
        string $status,
        string $summary,
        bool $isError = false,
        bool $includeLatestArchive = true,
    ): MailMessage {
        $message = new MailMessage;

        if ($isError) {
            $message->error();
        }

        return $this->appendDestinationDetails(
            $message
                ->from(
                    config('backup.notifications.mail.from.address'),
                    config('backup.notifications.mail.from.name'),
                )
                ->subject('['.config('app.name').'] '.$status)
                ->greeting('Notifikasi backup')
                ->line('Status: '.$status)
                ->line($summary)
                ->line('Waktu notifikasi: '.now()->format('d/m/Y H:i:s T'))
                ->line('Aplikasi: '.$this->applicationName()),
            $includeLatestArchive,
        );
    }

    protected function appendDestinationDetails(MailMessage $message, bool $includeLatestArchive = true): MailMessage
    {
        $destination = $this->backupDestination();

        if (! $destination instanceof BackupDestination) {
            $message->line('Lokasi tujuan: tidak tersedia.');

            return $includeLatestArchive
                ? $message->line('Arsip terbaru: belum tersedia.')
                : $message->line('Arsip baru: tidak tersedia karena proses backup gagal.');
        }

        $storageLocation = $destination->diskName();
        $bucket = config("filesystems.disks.{$destination->diskName()}.bucket");

        if (is_string($bucket) && $bucket !== '') {
            $storageLocation .= ' / bucket '.$bucket;
        }

        $message
            ->line('Lokasi penyimpanan: '.$storageLocation)
            ->line('Folder backup: '.$destination->backupName());

        if (! $includeLatestArchive) {
            return $message->line('Arsip baru: tidak tersedia karena proses backup gagal.');
        }

        $destination->fresh();
        $backup = $destination->newestBackup();

        if ($backup === null) {
            return $message->line('Arsip terbaru: belum tersedia.');
        }

        return $message
            ->line('Nama file: '.basename($backup->path()))
            ->line('Waktu arsip: '.$backup->date()->setTimezone(config('app.timezone'))->format('d/m/Y H:i:s T'))
            ->line('Ukuran arsip: '.Format::humanReadableSize($backup->sizeInBytes()));
    }
}
