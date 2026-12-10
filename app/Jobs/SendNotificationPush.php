<?php

namespace App\Jobs;

use App\Models\FcmDevice;
use App\Models\Notification;
use App\Services\FirebaseMessagingService;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendNotificationPush
{
    public function __construct(
        public readonly int $notificationId,
    ) {}

    public function handle(FirebaseMessagingService $messaging): void
    {
        $notification = Notification::query()->find($this->notificationId);

        if (! $notification) {
            Log::warning('Push notification skipped because its database record no longer exists.', [
                'notification_id' => $this->notificationId,
            ]);

            return;
        }

        $devices = FcmDevice::query()
            ->where('user_id', $notification->user_id)
            ->get();

        if ($devices->isEmpty()) {
            return;
        }

        if (! $messaging->isConfigured()) {
            Log::error('Push notification could not be sent because Firebase server credentials are not configured.', [
                'notification_id' => $notification->id,
                'device_count' => $devices->count(),
            ]);

            return;
        }

        foreach ($devices as $device) {
            try {
                $messaging->send($notification, $device);
            } catch (Throwable $exception) {
                Log::error('Push notification delivery failed for a registered device.', [
                    'notification_id' => $notification->id,
                    'device_id' => $device->id,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }
}
