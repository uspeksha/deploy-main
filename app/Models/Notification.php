<?php

namespace App\Models;

use App\Jobs\SendNotificationPush;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class Notification extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::created(function (Notification $notification): void {
            $notificationId = $notification->getKey();

            DB::afterCommit(function () use ($notificationId): void {
                Bus::dispatchSync(new SendNotificationPush($notificationId));
            });
        });
    }

    protected $fillable = [
        'user_id',
        'title',
        'message',
        'type',
        'target_page',
        'target_id',
        'is_read',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
