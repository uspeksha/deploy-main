<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaceEnrollment extends Model
{
    protected $fillable = [
        'user_id',
        'status',
        'consent_version',
        'consented_at',
        'consent_withdrawn_at',
        'model_version',
        'template',
        'photo_ciphertext',
        'photo_mime',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'consented_at' => 'datetime',
            'consent_withdrawn_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'template' => 'encrypted:array',
            'photo_ciphertext' => 'encrypted',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
