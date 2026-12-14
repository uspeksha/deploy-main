<?php

namespace App\Models;

use App\Services\FreelancePayrollCalculator;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $parent_id
 * @property string $status
 * @property string|null $tipe
 * @property string|null $submission_type
 * @property string|null $foto_masuk
 * @property string|null $foto_pulang
 * @property string|null $foto_pulang_2
 * @property string|null $foto_pulang_3
 * @property string|null $foto_pulang_4
 * @property string|null $foto_pulang_5
 * @property string|null $foto_pulang_6
 * @property string|null $foto_masuk_url
 * @property string|null $foto_pulang_url
 * @property string|null $foto_pulang_2_url
 * @property string|null $foto_pulang_3_url
 * @property string|null $foto_pulang_4_url
 * @property string|null $foto_pulang_5_url
 * @property string|null $foto_pulang_6_url
 * @property string|null $file_bukti
 * @property string|null $file_bukti_url
 * @property string|null $keterangan_izin_sakit
 * @property string|null $lokasi_masuk
 * @property string|null $lokasi_pulang
 * @property int|null $late_minutes
 * @property int|null $overtime_minutes
 * @property float|string|null $overtime_pay
 * @property Carbon|null $check_in_at
 * @property Carbon|null $check_out_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $lembur_start
 * @property Carbon|null $lembur_end
 * @property array<string, mixed>|null $workflow_status
 * @property-read User|null $user
 * @property-read Absensi|null $parent
 * @property-read Collection<int, Absensi> $children
 */
class Absensi extends Model
{
    use HasFactory;

    // Konstanta Gaji
    const DAILY_SALARY = 150000;           // Gaji normal

    const WEEKEND_DAILY_SALARY = 300000;   // 🆕 Gaji weekend (2x lipat)

    const HOURLY_SALARY = 18750;           // Gaji per jam normal

    const WEEKEND_HOURLY_SALARY = 37500;   // 🆕 Gaji per jam weekend (2x)

    const SALARY_PER_MINUTE = 312.5;

    const WEEKEND_SALARY_PER_MINUTE = 625; // 🆕 Per menit weekend

    const OVERTIME_REST_DEDUCTION_MINUTES = 30;

    protected $fillable = [
        'user_id',
        'shift_id',
        'leave_type_id',
        'check_in_lat',
        'check_in_lng',
        'check_out_lat',
        'check_out_lng',
        'status',
        'tipe',
        'submission_type',
        'hari_potong_cuti',
        'hari_unpaid',
        'file_bukti',
        'keterangan_izin_sakit',
        'keterangan_admin',
        'check_in_at',
        'check_out_at',
        'end_date',
        'total_days',
        'parent_id',
        'lokasi_masuk',
        'lokasi_pulang',
        'foto_masuk',
        'foto_pulang',
        'foto_pulang_2',
        'foto_pulang_3',
        'foto_pulang_4',
        'foto_pulang_5',
        'foto_pulang_6',
        'lembur_start',
        'lembur_end',
        'lembur_rest',
        'lembur_keterangan',
        'keterangan_goals',
        'workflow_status',
        'current_approval_level',
        'late_minutes',
        'rounded_late_minutes',
        'overtime_minutes',
        'is_weekend_overtime',
        'is_mocked',
        'status_approval',
        'hrd_approval_status',
        'approved_by',
        'approved_at',
        'base_salary',
        'late_penalty',
        'final_salary',
        'overtime_pay',
        'adjustment_salary',
        'is_kurang_8_jam',
        'jam_pulang_rencana',
    ];

    // ✅ FIX SECURITY: Field yang benar-benar sensitif tetap di guarded
    protected $guarded = [
        'rejected_by',
        'rejected_at',
        'adjustment_reason',
        'adjustment_by',
        'adjustment_at',
        'catatan_admin',
    ];

    protected $casts = [
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'check_in_lat' => 'decimal:7',
        'check_in_lng' => 'decimal:7',
        'check_out_lat' => 'decimal:7',
        'check_out_lng' => 'decimal:7',
        'end_date' => 'date',
        'approved_at' => 'datetime',
        'lembur_start' => 'datetime',
        'lembur_end' => 'datetime',
        'lembur_rest' => 'boolean',
        'is_weekend_overtime' => 'boolean',
        'is_mocked' => 'boolean',
        'adjustment_at' => 'datetime',
        'adjustment_salary' => 'decimal:2',
        'workflow_status' => 'array',
        'rejected_at' => 'datetime',
        'base_salary' => 'decimal:2',
        'late_penalty' => 'decimal:2',
        'final_salary' => 'decimal:2',
        'overtime_minutes' => 'integer',
        'overtime_pay' => 'decimal:2',
    ];

    protected $appends = [
        'late_duration_text',
        'is_late',
        'formatted_base_salary',
        'formatted_late_penalty',
        'formatted_final_salary',
        'formatted_overtime_pay',
    ];

    // ===================================================================
    // 🆕 HELPER: Cek apakah tanggal adalah weekend
    // ===================================================================
    public static function isWeekend($date): bool
    {
        $carbonDate = Carbon::parse($date);

        // dayOfWeek: 0=Sunday, 6=Saturday
        return in_array($carbonDate->dayOfWeek, [Carbon::SATURDAY, Carbon::SUNDAY]);
    }

    // ===================================================================
    // HELPER: Pembulatan keterlambatan ke kelipatan 15 menit
    // ===================================================================
    public static function roundLateMinutes(int $actualLateMinutes): int
    {
        if ($actualLateMinutes <= 0) {
            return 0;
        }

        return (int) ceil($actualLateMinutes / 15) * 15;
    }

    // ===================================================================
    // 🆕 HELPER: Hitung gaji (Support Weekend)
    // ===================================================================
    public static function calculateSalary(
        int $actualLateMinutes,
        string $status,
        ?string $tipe = null,
        bool $isWeekend = false,
        ?Carbon $checkIn = null,
        ?Carbon $checkOut = null,
        string $kategori = 'organik',
        bool $autoCheckoutForgot = false,
        ?int $freelanceDailyRate = null,
    ): array {
        $baseSalary = 0;
        $latePenalty = 0;
        $finalSalary = 0;
        $roundedLateMinutes = 0;

        $isHoliday = false;
        if ($checkIn) {
            $isHoliday = Holiday::isHoliday($checkIn);
        }

        if (strtolower($status) === 'hadir' || strtolower($tipe ?? '') === 'lembur') {
            $isFreelance = strtolower($kategori) === 'freelance';
            $isMultiplierDay = $isWeekend || $isHoliday;
            $dailySalary = $isMultiplierDay ? self::WEEKEND_DAILY_SALARY : self::DAILY_SALARY;
            $salaryPerMinute = $isMultiplierDay ? self::WEEKEND_SALARY_PER_MINUTE : self::SALARY_PER_MINUTE;

            // 🆕 HITUNG TOTAL JAM KERJA
            $workedMinutes = 0;
            if ($checkIn && $checkOut) {
                $effectiveCheckIn = $checkIn;

                // 🔥 KHUSUS FREELANCE & BORONGAN:
                // Gunakan jam 08:00 sebagai start rasio gaji pokok agar tidak "Double Potong" dengan late_penalty
                if (in_array(strtolower($kategori), ['freelance', 'borongan'])) {
                    $standardStart = $checkIn->copy()->setTime(8, 0, 0);
                    if ($checkIn->greaterThan($standardStart)) {
                        $effectiveCheckIn = $standardStart;
                    }
                }

                $workedMinutes = self::calculateWorkedMinutes($effectiveCheckIn, $checkOut);

                // 🔥 LOGIC AUTO-FLAG PENGINGAT ADMIN UNTUK ORGANIK
                if ($kategori === 'organik' && $autoCheckoutForgot) {
                    $workedMinutes = 0; // Set ke 0 agar gaji tidak terhitung otomatis
                }
            } else {
                // Kalo belum checkout, assume 8 jam kerja penuh
                $workedMinutes = 480; // 8 jam
            }

            // 🆕 PRORATA GAJI BERDASARKAN JAM KERJA
            $expectedMinutes = 480; // 8 jam kerja normal (exclude istirahat)
            $workRatio = min(1, $workedMinutes / $expectedMinutes); // Max 1 (100%)

            if ($isFreelance) {
                $dailyPay = FreelancePayrollCalculator::calculateDay(
                    $actualLateMinutes,
                    $freelanceDailyRate ?? FreelancePayrollCalculator::DAILY_RATE,
                );
                $baseSalary = $dailyPay['gross_pay'];
                $roundedLateMinutes = $dailyPay['charged_late_minutes'];
                $latePenalty = $dailyPay['late_deduction'];
            } else {
                $baseSalary = $dailySalary * $workRatio;
                $roundedLateMinutes = self::roundLateMinutes($actualLateMinutes);
                $latePenalty = $roundedLateMinutes * $salaryPerMinute;
            }

            $finalSalary = max(0, $baseSalary - $latePenalty);
        }

        return [
            'base_salary' => round($baseSalary, 2),
            'late_penalty' => round($latePenalty, 2),
            'final_salary' => round($finalSalary, 2),
            'rounded_late_minutes' => $roundedLateMinutes,
            'worked_minutes' => $workedMinutes ?? 0,
        ];
    }

    /**
     * Hitung total menit kerja (exclude istirahat 12:00-13:00)
     */
    private static function calculateWorkedMinutes(Carbon $checkIn, Carbon $checkOut): int
    {
        // Total menit dari check-in sampai check-out
        $totalMinutes = $checkIn->diffInMinutes($checkOut);

        // Define waktu istirahat: 12:00 - 13:00
        $restStart = $checkIn->copy()->setTime(12, 0, 0);
        $restEnd = $checkIn->copy()->setTime(13, 0, 0);

        // Cek apakah periode kerja overlap dengan jam istirahat
        if ($checkIn->lessThan($restEnd) && $checkOut->greaterThan($restStart)) {
            // Hitung overlap duration
            $overlapStart = $checkIn->greaterThan($restStart) ? $checkIn : $restStart;
            $overlapEnd = $checkOut->lessThan($restEnd) ? $checkOut : $restEnd;

            $restMinutes = $overlapStart->diffInMinutes($overlapEnd);
            $totalMinutes -= $restMinutes;
        }

        return max(0, $totalMinutes);
    }

    // ===================================================================
    // 🆕 HELPER: Hitung lembur (Support Weekend Multiplier)
    // ===================================================================
    public static function calculateOvertimeFromInput($startTime, $endTime, bool $hasRest, bool $isWeekend = false): array
    {
        $start = Carbon::parse($startTime);
        $end = Carbon::parse($endTime);
        $totalOvertimeMinutes = (int) $start->diffInMinutes($end, false);

        if ($totalOvertimeMinutes <= 0) {
            throw new \InvalidArgumentException('Waktu selesai lembur harus setelah waktu mulai.');
        }

        if ($totalOvertimeMinutes < 30) {
            return ['minutes' => 0, 'pay' => 0.0];
        }

        $deduction = $hasRest ? self::OVERTIME_REST_DEDUCTION_MINUTES : 0;
        $finalOvertimeMinutes = max(0, $totalOvertimeMinutes - $deduction);

        $isHoliday = Holiday::isHoliday($startTime);
        $isMultiplierDay = $isWeekend || $isHoliday;
        $hourlyRate = $isMultiplierDay ? self::WEEKEND_HOURLY_SALARY : self::HOURLY_SALARY;
        $overtimePay = ($finalOvertimeMinutes / 60) * $hourlyRate;

        return [
            'minutes' => (int) round($finalOvertimeMinutes),
            'pay' => (float) round($overtimePay, 2),
        ];
    }

    // ===================================================================
    // ACCESSORS (Tetap sama, cuma sekarang support weekend)
    // ===================================================================
    public function getLateDurationTextAttribute(): ?string
    {
        $lateMinutes = $this->late_minutes ?? 0;
        if ($lateMinutes <= 0 || strtolower($this->status ?? '') !== 'hadir') {
            if (strtolower($this->tipe ?? '') !== 'lembur') {
                return null;
            }
        }
        if ($lateMinutes < 60) {
            return "{$lateMinutes} menit";
        }
        $hours = floor($lateMinutes / 60);
        $minutes = $lateMinutes % 60;

        return $minutes > 0 ? "{$hours} jam {$minutes} menit" : "{$hours} jam";
    }

    public function getIsLateAttribute(): bool
    {
        $isHadirAtauLembur = strtolower($this->status ?? '') === 'hadir' || strtolower($this->tipe ?? '') === 'lembur';

        return ($this->late_minutes ?? 0) > 0 && $isHadirAtauLembur;
    }

    public function getFormattedBaseSalaryAttribute(): ?string
    {
        return $this->base_salary ? 'Rp '.number_format((float) $this->base_salary, 0, ',', '.') : null;
    }

    public function getFormattedLatePenaltyAttribute(): ?string
    {
        return $this->late_penalty ? 'Rp '.number_format((float) $this->late_penalty, 0, ',', '.') : null;
    }

    public function getFormattedFinalSalaryAttribute(): ?string
    {
        return $this->final_salary ? 'Rp '.number_format((float) $this->final_salary, 0, ',', '.') : null;
    }

    public function getFormattedOvertimePayAttribute(): ?string
    {
        return $this->overtime_pay ? 'Rp '.number_format((float) $this->overtime_pay, 0, ',', '.') : null;
    }

    // ===================================================================
    // RELATIONSHIPS
    // ===================================================================
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(AttendanceCorrection::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjustment_by');
    }

    /**
     * @return BelongsTo<Absensi, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Absensi, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
