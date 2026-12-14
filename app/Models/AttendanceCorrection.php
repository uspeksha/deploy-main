<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property Carbon|null $approved_at
 * @property Carbon|null $requested_check_in
 * @property Carbon|null $requested_check_out
 * @property Carbon|null $created_at
 * @property-read User|null $user
 * @property-read Absensi|null $absensi
 */
class AttendanceCorrection extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'absensi_id',
        'approved_by',
        'requested_check_in',
        'requested_check_out',
        'reason',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'requested_check_in' => 'datetime',
            'requested_check_out' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Absensi, $this>
     */
    public function absensi(): BelongsTo
    {
        return $this->belongsTo(Absensi::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
