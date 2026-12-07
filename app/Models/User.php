<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $id_karyawan
 * @property string|null $departemen
 * @property string $employment_type
 * @property string|null $work_location
 * @property-read string|null $tanggal_mulai_kerja
 * @property-read string|null $tanggal_berhak_cuti_tahunan
 * @property-read bool $cuti_tahunan_eligible
 * @property-read 'borongan'|'freelance'|'magang'|'organik' $kategori_absensi
 * @property-read Collection<int, EmployeeSalaryRate> $salaryRates
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable;

    public static function employmentTypeLabel(?string $employmentType): string
    {
        return match ($employmentType) {
            'organik' => 'Bulanan',
            'freelance' => 'Mingguan',
            default => ucfirst($employmentType ?? 'Belum diisi'),
        };
    }

    protected $fillable = [
        'name',
        'gender',
        'email',
        'password',
        'profile_photo_path',
        'id_karyawan',
        'departemen',
        'employment_type',
        'work_location',
        'phone',
        'address',
        'role',
        'registration_status',
        'is_active',
        'department_id',
        'branch_id',
        'position_id',
        'role_id',
        'nik',
        'phone',
        'address',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
        'sisa_cuti',
        'total_cuti_diambil',
        'tahun_cuti',

    ];

    public static function employmentTypeLabel(?string $employmentType): string
    {
        return match ($employmentType) {
            'organik' => 'Bulanan',
            'freelance' => 'Mingguan',
            default => ucfirst($employmentType ?? 'Belum diisi'),
        };
    }

    protected $guarded = [
        'is_admin',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'nik',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'sisa_cuti' => 'integer',
            'total_cuti_diambil' => 'integer',
            'tahun_cuti' => 'integer',
            'nik' => 'encrypted',
            'phone' => 'encrypted',
            'address' => 'encrypted',
            'bank_name' => 'encrypted',
            'bank_account_number' => 'encrypted',
            'bank_account_name' => 'encrypted',
        ];
    }

    public function annualLeaveStartDate(): ?Carbon
    {
        if ($this->employment_type !== 'organik') {
            return null;
        }

        $startDate = $this->employmentHistories()
            ->where('employment_type', 'organik')
            ->whereNull('end_date')
            ->orderByDesc('start_date')
            ->value('start_date');

        return $startDate ? Carbon::parse($startDate)->startOfDay() : null;
    }

    public function annualLeaveEligibilityDate(): ?Carbon
    {
        return $this->annualLeaveStartDate()?->addYearNoOverflow();
    }

    public function isEligibleForAnnualLeave(?Carbon $asOf = null): bool
    {
        $eligibilityDate = $this->annualLeaveEligibilityDate();

        return $eligibilityDate !== null
            && $eligibilityDate->lte(($asOf ?? today())->copy()->startOfDay());
    }

    public function synchronizeAnnualLeaveBalance(?Carbon $asOf = null): void
    {
        if ($this->employment_type !== 'organik' || ! $this->exists) {
            return;
        }

        $asOf = ($asOf ?? today())->copy()->startOfDay();
        $currentYear = (int) $asOf->year;

        DB::transaction(function () use ($asOf, $currentYear): void {
            $user = self::query()->lockForUpdate()->find($this->getKey());
            if (! $user || $user->employment_type !== 'organik') {
                return;
            }

            $eligible = $user->isEligibleForAnnualLeave($asOf);
            $balanceYear = (int) $user->tahun_cuti;
            if ($balanceYear !== $currentYear) {
                $user->update([
                    'sisa_cuti' => $eligible ? 12 : 0,
                    'total_cuti_diambil' => 0,
                    'tahun_cuti' => $currentYear,
                ]);
            } elseif (! $eligible && ((int) $user->sisa_cuti !== 0 || (int) $user->total_cuti_diambil !== 0)) {
                $user->update([
                    'sisa_cuti' => 0,
                    'total_cuti_diambil' => 0,
                ]);
            } elseif (
                $eligible
                && (int) $user->sisa_cuti === 0
                && (int) $user->total_cuti_diambil === 0
            ) {
                $user->update(['sisa_cuti' => 12]);
            }
        });

        $this->refresh();
    }

    public function annualLeaveRemaining(): int
    {
        return $this->isEligibleForAnnualLeave()
            ? max(0, (int) $this->sisa_cuti)
            : 0;
    }

    public static function cutiYangMemotong(): array
    {
        return ['cuti_tahunan', 'cuti_haji', 'cuti_umroh'];
    }

    /**
     * @return HasMany<Absensi, $this>
     */
    public function absensis(): HasMany
    {
        return $this->hasMany(Absensi::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function rbacRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    /**
     * @return HasMany<EmploymentHistory, $this>
     */
    public function employmentHistories(): HasMany
    {
        return $this->hasMany(EmploymentHistory::class);
    }

    /**
     * @return HasMany<EmployeeFamily, $this>
     */
    public function families(): HasMany
    {
        return $this->hasMany(EmployeeFamily::class);
    }

    /**
     * @return HasMany<EmployeeDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(EmployeeSchedule::class);
    }

    public function attendanceCorrections(): HasMany
    {
        return $this->hasMany(AttendanceCorrection::class);
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class);
    }

    public function employeeComponents(): HasMany
    {
        return $this->hasMany(EmployeeComponent::class);
    }

    /**
     * @return HasMany<Loan, $this>
     */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    public function approvedLoans(): HasMany
    {
        return $this->hasMany(Loan::class, 'approved_by');
    }

    /**
     * @return HasMany<Reimbursement, $this>
     */
    public function reimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class);
    }

    public function approvedReimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class, 'approved_by');
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class, 'created_by');
    }

    public function approvalLogs(): HasMany
    {
        return $this->hasMany(ApprovalLog::class, 'approver_id');
    }

    /**
     * @return HasMany<EmployeeSalaryRate, $this>
     */
    public function salaryRates(): HasMany
    {
        return $this->hasMany(EmployeeSalaryRate::class);
    }

    public function nextSalaryRateEffectiveAt(): Carbon
    {
        $effectiveAt = now();

        while ($this->salaryRates()->where('effective_at', $effectiveAt)->exists()) {
            $effectiveAt->addSecond();
        }

        return $effectiveAt;
    }

    public function profilePhotoDisplayUrl(): ?string
    {
        if (! $this->profile_photo_path) {
            return null;
        }

        return route('profile-photos.show', [
            'filename' => basename($this->profile_photo_path),
        ]);
    }

    public function dailyRateAt(Carbon|string|null $date = null): int
    {
        $effectiveAt = $date instanceof Carbon ? $date : Carbon::parse($date ?? now());
        $rates = $this->relationLoaded('salaryRates')
            ? $this->salaryRates
            : $this->salaryRates()->get();

        $rate = $rates
            ->filter(fn (EmployeeSalaryRate $rate): bool => $rate->effective_at->lte($effectiveAt))
            ->sortBy([
                ['effective_at', 'desc'],
                ['id', 'desc'],
            ])
            ->first();

        return (int) ($rate->daily_rate ?? EmployeeSalaryRate::LEGACY_DAILY_RATE);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'hrd';
    }

    public function isAdminOnly(): bool
    {
        return $this->role === 'admin';
    }

    public function isAnyAdmin(): bool
    {
        return $this->role === 'hrd';
    }

    /**
     * Get employee category for attendance logic.
     * Centralized logic to replace repetitive checks in Controllers.
     */
    public function getKategoriAbsensiAttribute(): string
    {
        $idKaryawan = strtoupper($this->id_karyawan ?? '');
        $empType = strtolower($this->employment_type ?? 'organik');

        // Order is important: check prefixes first
        if (strpos($idKaryawan, 'CS-AMB') === 0 || $empType === 'borongan') {
            return 'borongan';
        }

        if (strpos($idKaryawan, 'MG-AMB') === 0 || $empType === 'magang') {
            return 'magang';
        }

        if (strpos($idKaryawan, 'AMB') === 0 || $empType === 'freelance') {
            return 'freelance';
        }

        return 'organik';
    }
}
