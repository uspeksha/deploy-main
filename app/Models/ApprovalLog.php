<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/**
 * @property Carbon|null $acted_at
 * @property-read User|null $approver
 */
class ApprovalLog extends Model
{
    use HasFactory;

    public const ACTION_APPROVED = 'approved';

    public const ACTION_REJECTED = 'rejected';

    public const ACTION_CANCELLED = 'cancelled';

    protected $fillable = [
        'approval_flow_step_id',
        'approver_id',
        'subject_type',
        'subject_id',
        'action',
        'note',
        'acted_at',
        'status_before',
        'status_after',
        'details',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'acted_at' => 'datetime',
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $log): void {
            if (! ApprovalSubjectType::tryFrom((string) $log->subject_type)) {
                throw new InvalidArgumentException('Unsupported approval subject type.');
            }

            if (! in_array($log->action, [
                self::ACTION_APPROVED,
                self::ACTION_REJECTED,
                self::ACTION_CANCELLED,
            ], true)) {
                throw new InvalidArgumentException('Unsupported approval action.');
            }
        });
    }

    protected function performUpdate(Builder $query)
    {
        throw new LogicException('Approval logs are append-only and cannot be updated.');
    }

    protected function performDeleteOnModel(): void
    {
        throw new LogicException('Approval logs are append-only and cannot be deleted.');
    }

    /**
     * @return BelongsTo<ApprovalFlowStep, $this>
     */
    public function step(): BelongsTo
    {
        return $this->belongsTo(ApprovalFlowStep::class, 'approval_flow_step_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
