<?php

use App\Notifications\Backups\BackupHasFailedNotification;
use App\Notifications\Backups\BackupWasSuccessfulNotification;
use App\Notifications\Backups\HealthyBackupWasFoundNotification;
use App\Notifications\Backups\UnhealthyBackupWasFoundNotification;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;

it('sends a readable backup success notification with archive details', function () {
    $disk = Storage::fake('backup-notifications');
    $archive = 'Followme/2026-11-20-00-00-00.zip';
    $disk->put($archive, 'archive');

    $destination = new BackupDestination($disk, 'Followme', 'backup-notifications');
    $notification = new BackupWasSuccessfulNotification(new BackupWasSuccessful($destination));
    $message = $notification->toMail();

    expect($message->subject)->toBe('[Followme] Backup berhasil')
        ->and($message->introLines)->toContain(
            'Status: Backup berhasil',
            'Lokasi penyimpanan: backup-notifications',
            'Folder backup: Followme',
            'Nama file: 2026-11-20-00-00-00.zip',
        );
});

it('sends a readable backup failure notification without a misleading archive name', function () {
    $notification = new BackupHasFailedNotification(
        new BackupHasFailed(new RuntimeException('S3 credentials were rejected.')),
    );
    $message = $notification->toMail();

    expect($message->subject)->toBe('[Followme] Backup gagal')
        ->and($message->level)->toBe('error')
        ->and($message->introLines)->toContain(
            'Status: Backup gagal',
            'Arsip baru: tidak tersedia karena proses backup gagal.',
        )
        ->and(implode("\n", $message->introLines))->toContain('S3 credentials were rejected.')
        ->and(implode("\n", $message->introLines))->not->toContain('#0');

    $missingBucketNotification = new BackupHasFailedNotification(
        new BackupHasFailed(new InvalidArgumentException('ListObjectsV2 requires a non-empty parameter: Bucket')),
    );
    $missingBucketMessage = $missingBucketNotification->toMail();

    expect(implode("\n", $missingBucketMessage->introLines))
        ->toContain('AWS_BUCKET')
        ->not->toContain('ListObjectsV2')
        ->not->toContain('#0');
});

it('registers the installed backup health notification events for email', function () {
    $notifications = config('backup.notifications.notifications');

    expect($notifications)->toHaveKey(HealthyBackupWasFoundNotification::class)
        ->and($notifications)->toHaveKey(UnhealthyBackupWasFoundNotification::class)
        ->and($notifications[HealthyBackupWasFoundNotification::class])->toContain('mail')
        ->and($notifications[UnhealthyBackupWasFoundNotification::class])->toContain('mail');
});
