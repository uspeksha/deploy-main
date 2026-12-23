<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $status
 * @property list<float>|null $template
 * @property Carbon $consented_at
 * @property Carbon|null $consent_withdrawn_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $reviewed_at
 * @property string|null $photo_ciphertext
 * @property string|null $photo_mime
 */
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

    /**
     * @throws DecryptException
     */
    public function decryptedPhoto(): ?string
    {
        return $this->photo_ciphertext;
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
