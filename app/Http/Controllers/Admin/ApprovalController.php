<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\ActivityLog;
use App\Models\ApprovalLog;
use App\Models\EmployeeSalaryRate;
use App\Models\Notification;
use App\Models\User;
use App\Services\EmployeeImportService;
use App\Services\EmployeeRegistrationMailer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApprovalController extends Controller
{
    private function ensureHrdApprover(): void
    {
        abort_unless(auth()->user()->role === 'hrd', 403);
    }

    public function index()
    {
        return redirect()->route('admin.absensi.approval.hrd');
    }

    private function getSubmissions(Request $request, string $status = 'pending')
    {
        $category = $request->input('request_category', 'all');
        $query = Absensi::with('user')
            ->whereIn('status_approval', ['pending', 'approved', 'rejected'])
            ->where(function ($query) {
                $query->whereNull('hrd_approval_status')
                    ->orWhere('hrd_approval_status', '!=', 'cancelled');
            });

        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where('status_approval', $status);
        }

        if ($category === 'izin') {
            $query->where('absensis.tipe', 'izin')
                ->where(function ($query) {
                    $query->whereNull('absensis.submission_type')
                        ->orWhereIn('absensis.submission_type', ['izin_biasa', 'izin_pulang_cepat']);
                });
        } elseif ($category === 'cuti') {
            $query->where('absensis.tipe', 'izin')
                ->whereIn('absensis.submission_type', [
                    'cuti_tahunan', 'cuti_melahirkan', 'cuti_keguguran',
                    'cuti_haji', 'cuti_umroh', 'cuti_menikah', 'cuti_khitanan',
                    'cuti_baptis', 'cuti_meninggal', 'change_off', 'unpaid_leave',
                ]);
        }

        if ($search = $request->input('search')) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('id_karyawan', 'like', "%{$search}%");
            });
        }

        return $query->where(function ($query) use ($status) {
            $query->whereNull('parent_id')
                ->orWhereIn('absensis.tipe', ['telat', 'lembur'])
                ->when($status === 'rejected', function ($query) {
                    $query->orWhere(function ($query) {
                        $query->whereNotNull('absensis.parent_id')
                            ->where('absensis.status_approval', 'rejected')
                            ->whereHas('parent', function ($parentQuery) {
                                $parentQuery->where('status_approval', '!=', 'rejected');
                            });
                    });
                });
        })
            ->join('users', 'absensis.user_id', '=', 'users.id')
            ->select('absensis.*')
            ->orderBy('users.name')
            ->orderByDesc('absensis.check_in_at')
            ->get();
    }

    public function hrd(Request $request)
    {
        $this->ensureHrdApprover();
        $status = $request->input('status', 'pending');
        $category = $request->input('request_category', 'all');
        if (! in_array($category, ['all', 'izin', 'cuti'], true)) {
            $category = 'all';
        }
        $submissions = $this->getSubmissions($request, $status);
        $employeeStatus = $request->input('employee_status', 'all');
        if (! in_array($employeeStatus, ['active', 'inactive', 'all'], true)) {
            $employeeStatus = 'all';
        }
        $employeeType = $request->input('employee_type', 'freelance');
        if (! in_array($employeeType, ['freelance', 'organik'], true)) {
            $employeeType = 'freelance';
        }
        $employeeQuery = User::query()
            ->where('role', 'user')
            ->with('salaryRates')
            ->when($employeeStatus === 'active', function ($query) {
                $query->where(function ($query) {
                    $query->where('is_active', true)
                        ->orWhere('registration_status', 'pending');
                });
            })
            ->when($employeeStatus === 'inactive', function ($query) {
                $query->where('is_active', false)
                    ->where('registration_status', 'approved');
            })
            ->when($request->filled('employee_search'), function ($query) use ($request) {
                $search = $request->string('employee_search')->trim()->toString();
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('id_karyawan', 'like', "%{$search}%");
                });
            });
        $employeeCounts = (clone $employeeQuery)
            ->selectRaw('employment_type, COUNT(*) as aggregate')
            ->groupBy('employment_type')
            ->pluck('aggregate', 'employment_type');
        $employees = $employeeQuery
            ->where('employment_type', $employeeType)
            ->orderByDesc('created_at')
            ->paginate(15, ['*'], 'employee_page')
            ->withQueryString();
        $employeeImportPreview = $this->currentEmployeeImportPreview();

        return view('admin.absensi.approval.hrd', compact(
            'submissions',
            'status',
            'category',
            'employees',
            'employeeStatus',
            'employeeType',
            'employeeCounts',
            'employeeImportPreview',
        ));
    }

    public function downloadEmployeeImportTemplate()
    {
        $this->ensureHrdApprover();

        $headers = [
            'Employee ID', 'Full Name', 'Email', 'Mobile Phone', 'Residential Address',
            'Department', 'Employment Type', 'Join Date', 'Work Location', 'NIK',
            'Gender', 'Bank Name', 'Bank Account', 'Bank Account Holder', 'Daily Rate',
        ];

        return response()->streamDownload(
            fn () => print implode(',', $headers)."\r\n",
            'employee-import-template.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    public function previewEmployeeImport(Request $request, EmployeeImportService $importService)
    {
        $this->ensureHrdApprover();
        $previousToken = $request->session()->pull('employee_import_token');
        if (is_string($previousToken)) {
            Cache::forget($this->employeeImportCacheKey($previousToken));
        }

        $request->validate([
            'employee_file' => ['required', 'file', 'mimes:xlsx,csv', 'max:10240'],
        ]);

        $preview = $importService->preview($request->file('employee_file'));

        $token = (string) Str::uuid();
        $preview['hrd_user_id'] = auth()->id();
        Cache::put(
            $this->employeeImportCacheKey($token),
            Crypt::encryptString(json_encode($preview, JSON_THROW_ON_ERROR)),
            now()->addHour(),
        );
        $request->session()->put('employee_import_token', $token);

        return redirect()
            ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
            ->with('success', 'Pratinjau impor siap. Akun belum dibuat; periksa hasilnya sebelum konfirmasi.');
    }

    public function confirmEmployeeImport(
        Request $request,
        EmployeeRegistrationMailer $registrationMailer,
    ) {
        $this->ensureHrdApprover();
        $token = $request->session()->get('employee_import_token');
        if (! is_string($token)) {
            return redirect()
                ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
                ->with('warning', 'Pratinjau impor tidak ditemukan. Unggah file lagi.');
        }

        $encryptedPreview = Cache::get($this->employeeImportCacheKey($token));
        if (! is_string($encryptedPreview)) {
            $request->session()->forget('employee_import_token');

            return redirect()
                ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
                ->with('warning', 'Pratinjau impor sudah kedaluwarsa. Unggah file lagi.');
        }

        $preview = json_decode(Crypt::decryptString($encryptedPreview), true, flags: JSON_THROW_ON_ERROR);
        abort_unless(($preview['hrd_user_id'] ?? null) === auth()->id(), 403);
        if (($preview['errors'] ?? []) !== [] || ($preview['rows'] ?? []) === []) {
            throw ValidationException::withMessages([
                'employee_import' => 'Ada baris bermasalah. Perbaiki file lalu unggah kembali; tidak ada akun yang dibuat.',
            ]);
        }

        if ($preview['uses_organization'] ?? false) {
            $request->validate([
                'confirm_organization_department' => ['required', 'accepted'],
            ], [
                'confirm_organization_department.accepted' => 'Pastikan kolom Organization memang berisi nama departemen.',
            ]);
        }

        try {
            $accounts = DB::transaction(function () use ($preview): array {
                $accounts = [];
                foreach ($preview['rows'] as $index => $row) {
                    if (User::query()->whereRaw('LOWER(email) = ?', [$row['email']])->exists()
                        || User::query()->whereRaw('LOWER(id_karyawan) = ?', [strtolower($row['id_karyawan'])])->exists()) {
                        throw ValidationException::withMessages([
                            'employee_import' => 'Email atau Employee ID pada baris data '.($index + 2).' sudah terdaftar sejak pratinjau dibuat. Unggah file kembali untuk memeriksa ulang.',
                        ]);
                    }

                    $temporaryPassword = Str::password(6, true, true, true, false);
                    $user = User::create([
                        'name' => $row['name'],
                        'gender' => $row['gender'] ?: null,
                        'email' => $row['email'],
                        'id_karyawan' => $row['id_karyawan'],
                        'phone' => $row['phone'],
                        'address' => $row['address'],
                        'departemen' => $row['departemen'],
                        'employment_type' => $row['employment_type'],
                        'work_location' => $row['work_location'],
                        'nik' => $row['nik'],
                        'bank_name' => $row['bank_name'],
                        'bank_account_number' => $row['bank_account_number'],
                        'bank_account_name' => $row['bank_account_name'],
                        'password' => Hash::make($temporaryPassword),
                        'role' => 'user',
                        'registration_status' => 'pending',
                        'is_active' => false,
                    ]);

                    $user->employmentHistories()->create([
                        'employment_type' => $user->employment_type,
                        'start_date' => $row['start_date'],
                    ]);

                    if ($user->employment_type === 'freelance') {
                        $user->salaryRates()->create([
                            'daily_rate' => (int) $row['daily_rate'],
                            'effective_at' => now(),
                            'recorded_by' => auth()->id(),
                        ]);
                    }

                    $accounts[] = [$user, $temporaryPassword];
                }

                return $accounts;
            });
        } catch (ValidationException $exception) {
            Cache::forget($this->employeeImportCacheKey($token));
            $request->session()->forget('employee_import_token');

            throw $exception;
        }

        $sentCount = 0;
        foreach ($accounts as [$employee, $temporaryPassword]) {
            if ($registrationMailer->sendTemporaryPassword($employee, $temporaryPassword)) {
                $employee->update([
                    'registration_status' => 'approved',
                    'is_active' => true,
                ]);
                $sentCount++;
            }
        }

        $pendingCount = count($accounts) - $sentCount;
        ActivityLog::log(
            'Bulk Create Employee Accounts',
            'Jumlah akun: '.count($accounts),
            'HRD mengimpor '.count($accounts)." akun karyawan; {$sentCount} email akses berhasil diproses.",
        );

        Cache::forget($this->employeeImportCacheKey($token));
        $request->session()->forget('employee_import_token');

        if ($pendingCount > 0) {
            return redirect()
                ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
                ->with('warning', count($accounts).' akun tersimpan. '.$pendingCount.' email belum terkirim; akun tersebut tetap menunggu dan dapat dikirimi ulang dari daftar karyawan.');
        }

        return redirect()
            ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
            ->with('success', count($accounts).' akun karyawan berhasil dibuat dan email akses dikirim.');
    }

    public function cancelEmployeeImport(Request $request)
    {
        $this->ensureHrdApprover();
        $token = $request->session()->pull('employee_import_token');
        if (is_string($token)) {
            Cache::forget($this->employeeImportCacheKey($token));
        }

        return redirect()
            ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
            ->with('success', 'Pratinjau impor dibatalkan. Tidak ada akun yang dibuat.');
    }

    private function currentEmployeeImportPreview(): ?array
    {
        $token = session('employee_import_token');
        if (! is_string($token)) {
            return null;
        }

        $encryptedPreview = Cache::get($this->employeeImportCacheKey($token));
        if (! is_string($encryptedPreview)) {
            session()->forget('employee_import_token');
            session()->flash('warning', 'Pratinjau impor sudah kedaluwarsa. Unggah file lagi.');

            return null;
        }

        $preview = json_decode(Crypt::decryptString($encryptedPreview), true, flags: JSON_THROW_ON_ERROR);
        abort_unless(($preview['hrd_user_id'] ?? null) === auth()->id(), 403);

        return $preview;
    }

    private function employeeImportCacheKey(string $token): string
    {
        return 'employee-import-preview:'.$token;
    }

    public function createEmployeeAccount(
        Request $request,
        EmployeeRegistrationMailer $registrationMailer,
    ) {
        abort_unless(auth()->user()->role === 'hrd', 403);

        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'in:male,female'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'id_karyawan' => ['required', 'string', 'max:255', 'unique:users,id_karyawan'],
            'phone' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:1000'],
            'departemen' => ['required', 'string', 'max:255'],
            'employment_type' => ['required', 'in:organik,freelance'],
            'start_date' => ['required', 'date', 'before_or_equal:today'],
            'work_location' => ['required', 'in:office,produksi'],
            'nik' => ['required', 'digits:16'],
            'bank_name' => ['required', 'in:BCA,BRI'],
            'bank_account_number' => ['required', 'string', 'max:40'],
            'bank_account_name' => ['required', 'string', 'max:255'],
            'daily_rate' => ['required_if:employment_type,freelance', 'nullable', 'integer', 'min:1', 'max:100000000'],
        ]);

        if ($validator->fails()) {
            return back()
                ->withErrors($validator)
                ->withInput($request->except([
                    'nik',
                    'phone',
                    'address',
                    'bank_name',
                    'bank_account_number',
                    'bank_account_name',
                ]));
        }

        $validated = $validator->validated();
        $startDate = $validated['start_date'];
        unset($validated['start_date']);
        $dailyRate = (int) ($validated['daily_rate'] ?? EmployeeSalaryRate::LEGACY_DAILY_RATE);
        unset($validated['daily_rate']);
        $temporaryPassword = Str::password(6, true, true, true, false);
        $user = DB::transaction(function () use ($validated, $dailyRate, $temporaryPassword, $startDate): User {
            $user = User::create([
                ...$validated,
                'password' => Hash::make($temporaryPassword),
                'role' => 'user',
                'registration_status' => 'pending',
                'is_active' => false,
            ]);

            $user->employmentHistories()->create([
                'employment_type' => $user->employment_type,
                'start_date' => $startDate,
            ]);

            if ($user->employment_type === 'freelance') {
                $user->salaryRates()->create([
                    'daily_rate' => $dailyRate,
                    'effective_at' => now(),
                    'recorded_by' => auth()->id(),
                ]);
            }

            return $user;
        });

        $emailSent = $registrationMailer->sendTemporaryPassword($user, $temporaryPassword);
        if ($emailSent) {
            $user->update([
                'registration_status' => 'approved',
                'is_active' => true,
            ]);
        }

        ActivityLog::log(
            'Create Employee Account',
            "User: {$user->name}",
            $emailSent
                ? 'HRD membuat akun karyawan dan mengirim password sementara melalui email.'
                : 'HRD membuat akun karyawan; pengiriman password sementara gagal.',
        );

        return redirect()->route('admin.absensi.approval.hrd', ['section' => 'employees'])->with(
            $emailSent ? 'success' : 'warning',
            $emailSent
                ? 'Akun berhasil dibuat dan password sementara dikirim ke email karyawan.'
                : 'Akun tersimpan tetapi belum aktif karena email gagal dikirim. Konfigurasi SMTP lalu gunakan tombol kirim ulang.',
        );
    }

    public function updateEmployeeSalaryRate(Request $request, User $user)
    {
        $this->ensureHrdApprover();
        abort_unless(
            $user->registration_status === 'approved'
                && $user->kategori_absensi === 'freelance',
            404,
        );

        $validated = $request->validate([
            'daily_rate' => ['required', 'integer', 'min:1', 'max:100000000'],
        ]);
        $effectiveAt = $user->nextSalaryRateEffectiveAt();

        $user->salaryRates()->create([
            'daily_rate' => $validated['daily_rate'],
            'effective_at' => $effectiveAt,
            'recorded_by' => auth()->id(),
        ]);

        ActivityLog::log(
            'Update Employee Daily Rate',
            "User: {$user->name}",
            [
                'daily_rate' => (int) $validated['daily_rate'],
                'effective_at' => $effectiveAt->toDateTimeString(),
            ],
        );

        return redirect()
            ->route('admin.absensi.approval.hrd', ['section' => 'employees'])
            ->with('success', "Tarif harian {$user->name} berhasil diperbarui. Riwayat tarif sebelumnya tetap tersimpan.");
    }

    public function resendEmployeeCredentials(
        Request $request,
        User $user,
        EmployeeRegistrationMailer $registrationMailer,
    ) {
        abort_unless(auth()->user()->role === 'hrd', 403);

        $employeeListQuery = array_filter([
            'section' => 'employees',
            'employee_type' => in_array($request->query('employee_type'), ['freelance', 'organik'], true)
                ? $request->query('employee_type')
                : 'freelance',
            'employee_status' => in_array($request->query('employee_status'), ['active', 'inactive', 'all'], true)
                ? $request->query('employee_status')
                : null,
            'employee_search' => is_string($request->query('employee_search')) && trim($request->query('employee_search')) !== ''
                ? trim($request->query('employee_search'))
                : null,
            'employee_page' => filter_var($request->query('employee_page'), FILTER_VALIDATE_INT) > 0
                ? (int) $request->query('employee_page')
                : null,
        ], fn ($value) => $value !== null);

        if ($user->registration_status !== 'pending' || $user->is_active) {
            return redirect()
                ->route('admin.absensi.approval.hrd', $employeeListQuery)
                ->with('error', 'Akun ini tidak menunggu pengiriman akses.');
        }

        $temporaryPassword = Str::password(6, true, true, true, false);
        $user->update(['password' => Hash::make($temporaryPassword)]);

        if (! $registrationMailer->sendTemporaryPassword($user, $temporaryPassword)) {
            return redirect()
                ->route('admin.absensi.approval.hrd', $employeeListQuery)
                ->with('warning', 'Email gagal dikirim. Akun tetap tidak aktif; periksa konfigurasi SMTP lalu coba lagi.');
        }

        $user->update([
            'registration_status' => 'approved',
            'is_active' => true,
        ]);

        ActivityLog::log(
            'Resend Employee Credentials',
            "User: {$user->name}",
            'HRD mengirim ulang password sementara dan mengaktifkan akun karyawan.',
        );

        return redirect()
            ->route('admin.absensi.approval.hrd', $employeeListQuery)
            ->with('success', 'Password sementara berhasil dikirim dan akun karyawan sudah aktif.');
    }

    public function handleAction(Request $request, Absensi $absensi, string $action)
    {
        return DB::transaction(function () use ($request, $absensi, $action) {
            $absensi = Absensi::query()
                ->with('user')
                ->lockForUpdate()
                ->findOrFail($absensi->id);
            $this->ensureDecisionApprover($absensi);
            User::query()->whereKey($absensi->user_id)->lockForUpdate()->first();

            if (! in_array(
                strtolower((string) ($absensi->hrd_approval_status ?? $absensi->status_approval)),
                ['pending', 'menunggu', 'waiting'],
                true,
            )) {
                return back()->with('error', 'Pengajuan sudah diproses sebelumnya.');
            }
            abort_if((int) $absensi->user_id === (int) auth()->id(), 403, 'HRD tidak dapat memproses pengajuannya sendiri.');

            if ($action === 'approve' && ! $this->hasValidOvertimeInterval($absensi)) {
                return back()->with(
                    'error',
                    'Pengajuan lembur tidak dapat disetujui karena jam selesai harus setelah jam mulai.',
                );
            }

            if ($action === 'approve' && ($leaveError = $this->annualLeaveApprovalError($absensi))) {
                return back()->with('error', $leaveError);
            }

            $currentApprover = auth()->user()->role === 'admin' ? 'Admin' : 'HRD';
            $workflowKey = 'hrd';

            $workflowStatus = ['hrd' => 'pending'];

            $submissionType = $absensi->tipe ?? 'absensi';
            $targetPageMap = [
                'lembur' => '/lembur_detail',
                'sakit' => '/sakit_detail',
                'izin' => '/izin_detail',
                'absensi' => '/absensi_detail',
            ];
            $targetPage = $targetPageMap[$submissionType] ?? '/absensi';

            // =====================================================
            // 🟥 REJECT ACTION
            // =====================================================
            if ($action === 'reject') {
                $request->validate(['catatan_admin' => 'required|min:5']);
                $workflowStatus[$workflowKey] = 'rejected';
                $rejectedBy = $workflowKey;
                $resubmitLevel = $this->determineResubmitLevel($rejectedBy, $workflowStatus);
                $resetWorkflow = $this->resetWorkflowFromLevel($workflowStatus, $resubmitLevel, $absensi->user->work_location ?? 'office');

                // ✅ CEK APAKAH INI IZIN/SAKIT (GAK ADA GAJI)
                $isLeaveType = in_array(strtolower($absensi->status ?? ''), ['izin', 'sakit']) ||
                               in_array(strtolower($absensi->tipe ?? ''), ['izin', 'sakit']);

                Log::info('🔍 [REJECT] Processing rejection', [
                    'id' => $absensi->id,
                    'tipe' => $absensi->tipe,
                    'status' => $absensi->status,
                    'is_leave_type' => $isLeaveType,
                ]);

                // ✅ HITUNG GAJI BERDASARKAN TIPE
                if ($isLeaveType) {
                    // IZIN/SAKIT → Gak ada gaji
                    $finalSalary = 0;
                    $baseSalary = 0;
                    $latePenalty = 0;

                    Log::info('💰 [REJECT] Leave type - No salary');

                } else {
                    // HADIR/LEMBUR → Ada gaji pokok, tapi lembur gak masuk

                    // Pastikan base_salary udah ada (kalo belum, hitung dulu)
                    if ($absensi->base_salary === null) {
                        $salaryData = Absensi::calculateSalary(
                            $absensi->late_minutes ?? 0,
                            $absensi->status,
                            null, // Bukan lembur
                            $absensi->is_weekend_overtime ?? false,
                            $absensi->check_in_at,
                            $absensi->check_out_at,
                            $absensi->user->kategori_absensi,
                            $absensi->catatan_admin === 'AUTO_CHECKOUT_LUPA_ABSEN',
                            $absensi->user->dailyRateAt($absensi->check_in_at),
                        );

                        $baseSalary = $salaryData['base_salary'];
                        $latePenalty = $salaryData['late_penalty'];

                        Log::info('💰 [REJECT] Calculated base salary', [
                            'base_salary' => $baseSalary,
                            'late_penalty' => $latePenalty,
                        ]);

                    } else {
                        // Udah ada, pake yang ada
                        $baseSalary = $absensi->base_salary;
                        $latePenalty = $absensi->late_penalty ?? 0;

                        Log::info('💰 [REJECT] Using existing base salary', [
                            'base_salary' => $baseSalary,
                            'late_penalty' => $latePenalty,
                        ]);
                    }

                    // FINAL SALARY = Gaji Pokok - Potongan (TANPA LEMBUR)
                    $finalSalary = $baseSalary - $latePenalty;

                    Log::info('💰 [REJECT] Final salary (no overtime)', [
                        'final_salary' => $finalSalary,
                    ]);
                }

                // ✅ UPDATE DATABASE
                $absensi->forceFill([
                    'status_approval' => 'rejected',
                    'hrd_approval_status' => 'rejected',
                    'approved_by' => null,
                    'approved_at' => null,
                    'catatan_admin' => $request->catatan_admin,
                    'rejected_by' => $rejectedBy,
                    'rejected_at' => now(),
                    'workflow_status' => $resetWorkflow,
                    'current_approval_level' => $resubmitLevel,

                    // ✅ ACTIVITY LOG
                    // Log penolakan absensi

                    // ✅ RESET LEMBUR (karena lembur ditolak)
                    'overtime_minutes' => 0,
                    'overtime_pay' => 0,

                    // ✅ TETEP KASIH GAJI POKOK (kalo bukan izin/sakit)
                    'base_salary' => $baseSalary,
                    'late_penalty' => $latePenalty,
                    'final_salary' => $finalSalary, // ✅ Gaji pokok - potongan (tanpa lembur)
                ])->save();

                ActivityLog::log('Reject Pengajuan', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name}", "Alasan: {$request->catatan_admin}");

                Log::info('✅ [REJECT] Updated main record', [
                    'id' => $absensi->id,
                    'final_salary' => $finalSalary,
                ]);

                // ✅ UPDATE CHILDREN (kalo ada)
                if ($absensi->children()->exists()) {
                    $absensi->children()->update([
                        'status_approval' => 'rejected',
                        'hrd_approval_status' => 'rejected',
                        'approved_by' => null,
                        'workflow_status' => $resetWorkflow,
                        'current_approval_level' => $resubmitLevel,
                        'rejected_by' => $rejectedBy,
                        'rejected_at' => now(),
                        'catatan_admin' => $request->catatan_admin,
                        'approved_at' => null,
                        'overtime_minutes' => 0,
                        'overtime_pay' => 0,
                        'base_salary' => $baseSalary,
                        'late_penalty' => $latePenalty,
                        'final_salary' => $finalSalary,
                    ]);

                    Log::info('✅ Synced REJECT status to '.$absensi->children()->count().' child records');
                }

                $this->recordApprovalLog($absensi, 'rejected', $request->input('catatan_admin'));

                // ✅ NOTIFIKASI
                $this->createApprovalNotification([
                    'user_id' => $absensi->user_id,
                    'title' => 'Pengajuan '.ucfirst($submissionType).' Ditolak ❌',
                    'message' => "Pengajuan kamu ditolak oleh $currentApprover. Alasan: ".$request->catatan_admin,
                    'type' => "{$submissionType}_rejected",
                    'target_page' => $targetPage,
                    'target_id' => $absensi->id,
                ]);

                return back()->with('success', 'Pengajuan ditolak. Gaji pokok tetap dihitung.');
            }

            // =====================================================
            // ✅ APPROVE ACTION
            // =====================================================
            if ($action === 'approve') {
                $workflowStatus[$workflowKey] = 'approved';

                // HRD is the only approval level.

                // 🆕 INTEGRASI KOREKSI ABSENSI
                if ($absensi->tipe === 'koreksi lupa absen') {
                    DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover) {
                        $updateData = [
                            'status' => 'hadir',
                            'tipe' => 'normal',
                            'status_approval' => 'approved',
                            'hrd_approval_status' => 'approved',
                            'approved_by' => auth()->id(),
                            'approved_at' => now(),
                            'workflow_status' => $workflowStatus,
                            'rejected_by' => null,
                            'rejected_at' => null,
                        ];

                        if ($absensi->user->employment_type === 'organik') {
                            $updateData['base_salary'] = 0;
                            $updateData['final_salary'] = 0;
                        } else {
                            $salaryData = Absensi::calculateSalary(
                                0,
                                'hadir',
                                'normal',
                                Absensi::isWeekend($absensi->check_in_at),
                                $absensi->check_in_at,
                                $absensi->check_out_at,
                                $absensi->user->employment_type,
                                $absensi->catatan_admin === 'AUTO_CHECKOUT_LUPA_ABSEN',
                                $absensi->user->dailyRateAt($absensi->check_in_at),
                            );
                            $updateData['base_salary'] = $salaryData['base_salary'];
                            $updateData['final_salary'] = $salaryData['final_salary'];
                        }

                        $absensi->update($updateData);

                        $this->createApprovalNotification([
                            'user_id' => $absensi->user_id,
                            'title' => 'Pengajuan Koreksi Disetujui ✅',
                            'message' => "Pengajuan koreksi absen kamu telah disetujui oleh $currentApprover.",
                            'type' => 'koreksi_approved',
                            'target_page' => '/absensi',
                            'target_id' => $absensi->id,
                        ]);

                        ActivityLog::log('Approve Koreksi Final', "Koreksi ID: {$absensi->id} dari {$absensi->user->name}", "Persetujuan final oleh: {$currentApprover}");
                    });

                    $this->recordApprovalLog($absensi, 'approved', $request->input('catatan_admin'));

                    return back()->with('success', 'Koreksi berhasil disetujui.');
                }

                // 🔥 FIX: CEK APAKAH INI IZIN/SAKIT (BUKAN LEMBUR/HADIR)
                $isLeaveType = in_array(strtolower($absensi->status ?? ''), ['izin', 'sakit']) ||
                               in_array(strtolower($absensi->tipe ?? ''), ['izin', 'sakit']);

                Log::info('🔍 [APPROVAL] Processing final approval', [
                    'id' => $absensi->id,
                    'tipe' => $absensi->tipe,
                    'status' => $absensi->status,
                    'is_leave_type' => $isLeaveType,
                    'has_children' => $absensi->children()->exists(),
                ]);

                // 🔥 FIX: JANGAN HITUNG GAJI UNTUK IZIN/SAKIT
                // 🔥 MODIFIKASI FINAL APPROVAL UNTUK IZIN/SAKIT 🔥
                if ($isLeaveType) {
                    Log::info('⏭️ [FINAL APPROVAL] Leave type processing');

                    DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover, $submissionType, $targetPage) {
                        // 1. UPDATE DATA UTAMA (PARENT)
                        $updateData = [
                            'status_approval' => 'approved',
                            'hrd_approval_status' => 'approved',
                            'approved_by' => auth()->id(),
                            'approved_at' => now(),
                            'workflow_status' => $workflowStatus,
                            'rejected_by' => null,
                            'rejected_at' => null,
                            'overtime_minutes' => 0,
                            'overtime_pay' => 0,
                            'base_salary' => 0,
                            'late_penalty' => 0,
                            'final_salary' => 0,
                        ];

                        // 🆕 LOGIKA IZIN SETENGAH HARI
                        if ($absensi->jam_pulang_rencana) {
                            $checkInDate = Carbon::parse($absensi->check_in_at)->format('Y-m-d');
                            $checkOutDateTime = Carbon::parse($checkInDate.' '.$absensi->jam_pulang_rencana);
                            $updateData['check_out_at'] = $checkOutDateTime;

                            // Hitung gaji ulang karena jam pulang berubah
                            $salaryData = Absensi::calculateSalary(
                                $absensi->late_minutes ?? 0,
                                'hadir', // Anggap hadir karena kerja setengah hari
                                null,
                                $absensi->is_weekend_overtime ?? false,
                                $absensi->check_in_at,
                                $checkOutDateTime,
                                $absensi->user->kategori_absensi,
                                $absensi->catatan_admin === 'AUTO_CHECKOUT_LUPA_ABSEN',
                                $absensi->user->dailyRateAt($absensi->check_in_at),
                            );

                            $updateData['status'] = 'hadir'; // Ubah status jadi hadir tapi durasi kurang
                            $updateData['base_salary'] = $salaryData['base_salary'];
                            $updateData['late_penalty'] = $salaryData['late_penalty'];
                            $updateData['final_salary'] = $salaryData['final_salary'];
                        }

                        $absensi->update($updateData);

                        $user = User::find($absensi->user_id);

                        if ($user && $absensi->parent_id === null && $absensi->hari_potong_cuti > 0) {
                            $hariCuti = $absensi->hari_potong_cuti;

                            $user->update([
                                'sisa_cuti' => max(0, $user->sisa_cuti - $hariCuti),
                                'total_cuti_diambil' => $user->total_cuti_diambil + $hariCuti,
                            ]);
                            Log::info('✅ [CUTI] Berhasil potong saldo saat approve', [
                                'user' => $user->name,
                                'hari_potong' => $hariCuti,
                                'hari_unpaid' => $absensi->hari_unpaid,
                                'sisa_cuti_sekarang' => $user->fresh()->sisa_cuti,
                            ]);
                        } else {
                            Log::info('⏭️ [CUTI] Skip potong — bukan parent atau tidak ada hari yang dipotong.');
                        }

                        // 3. UPDATE SEMUA ANAKNYA (CHILD RECORDS) JIKA MULTI-DAY
                        if ($absensi->children()->exists()) {
                            $absensi->children()->update([
                                'status_approval' => 'approved',
                                'hrd_approval_status' => 'approved',
                                'approved_by' => auth()->id(),
                                'workflow_status' => $workflowStatus,
                                'current_approval_level' => $absensi->current_approval_level,
                                'approved_at' => now(),
                                'rejected_by' => null,
                                'rejected_at' => null,
                                'base_salary' => 0,
                                'late_penalty' => 0,
                                'final_salary' => 0,
                            ]);
                            Log::info('✅ [SYNC] Anak record ikut di-approve');
                        }

                        // 4. KIRIM NOTIFIKASI KE USER
                        $this->createApprovalNotification([
                            'user_id' => $absensi->user_id,
                            'title' => 'Pengajuan '.ucfirst($submissionType).' Disetujui ✅',
                            'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                            'type' => "{$submissionType}_approved",
                            'target_page' => $targetPage,
                            'target_id' => $absensi->id,
                        ]);

                        ActivityLog::log('Approve Pengajuan Final', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name}", "Persetujuan final oleh: {$currentApprover}");
                    });

                } else {

                    // Detect kategori
                    $idKaryawan = $absensi->user->id_karyawan ?? '';
                    $kategori = strtolower($absensi->user->employment_type ?? 'organik');
                    if (strpos($idKaryawan, 'CS-AMB') === 0) {
                        $kategori = 'borongan';
                    } elseif (strpos($idKaryawan, 'MG-AMB') === 0) {
                        $kategori = 'magang';
                    } elseif (strpos($idKaryawan, 'AMB') === 0) {
                        $kategori = 'freelance';
                    }

                    // Pastikan base_salary & late_penalty ada
                    if ($absensi->base_salary === null) {
                        $salaryData = Absensi::calculateSalary(
                            $absensi->late_minutes ?? 0,
                            $absensi->status,
                            $absensi->tipe,
                            false,
                            $absensi->check_in_at,
                            $absensi->check_out_at,
                            $kategori,
                            $absensi->catatan_admin === 'AUTO_CHECKOUT_LUPA_ABSEN',
                            $absensi->user->dailyRateAt($absensi->check_in_at),
                        );
                        $absensi->base_salary = $salaryData['base_salary'];
                        $absensi->late_penalty = $salaryData['late_penalty'];
                        $absensi->save();
                        $absensi->refresh();
                    }

                    $overtimeMinutes = 0;
                    $overtimePay = 0;

                    // HITUNG LEMBUR (hanya untuk tipe lembur yang punya data jam)
                    if (strtolower($absensi->tipe ?? '') === 'lembur' && $absensi->lembur_start && $absensi->lembur_end) {
                        try {
                            $overtimeData = Absensi::calculateOvertimeFromInput(
                                $absensi->lembur_start,
                                $absensi->lembur_end,
                                (bool) $absensi->lembur_rest,
                                (bool) $absensi->is_weekend_overtime
                            );

                            $overtimeMinutes = $overtimeData['minutes'];
                            $overtimePay = $overtimeData['pay'];

                            Log::info('✅ [OVERTIME] Calculated', [
                                'minutes' => $overtimeMinutes,
                                'pay' => $overtimePay,
                            ]);

                        } catch (\Exception $e) {
                            Log::error('❌ Gagal kalkulasi lembur saat approval', [
                                'absensi_id' => $absensi->id,
                                'error' => $e->getMessage(),
                            ]);
                            $overtimeMinutes = 0;
                            $overtimePay = 0;
                        }
                    }

                    // HITUNG FINAL SALARY
                    $gajiPokok = $absensi->base_salary ?? 0;
                    $potongan = $absensi->late_penalty ?? 0;
                    $newFinalSalary = ($gajiPokok - $potongan) + $overtimePay;

                    Log::info('💰 [SALARY] Calculation', [
                        'base' => $gajiPokok,
                        'penalty' => $potongan,
                        'overtime' => $overtimePay,
                        'final' => $newFinalSalary,
                    ]);

                    DB::transaction(function () use ($absensi, $workflowStatus, $overtimeMinutes, $overtimePay, $newFinalSalary, $currentApprover, $submissionType, $targetPage) {

                        // 🔥 FIX: JIKA INI RECORD ANAK, UPDATE DATA KE PARENT
                        if ($absensi->parent_id) {
                            $parent = Absensi::find($absensi->parent_id);
                            if ($parent) {
                                // Jika anak adalah 'telat', reset parent's late_minutes ke 0 DAN JAM MASUK KE 08:00
                                if ($absensi->tipe === 'telat') {
                                    $checkInDate = Carbon::parse($parent->check_in_at)->format('Y-m-d');
                                    $parent->update([
                                        'check_in_at' => $checkInDate.' 08:00:00', // <--- Pindah ke parent!
                                        'late_minutes' => 0,
                                        'late_penalty' => 0,
                                        'final_salary' => $parent->base_salary + ($parent->overtime_pay ?? 0),
                                    ]);
                                }
                                // Jika anak adalah 'lembur', update parent's overtime
                                if ($absensi->tipe === 'lembur') {
                                    $parent->update([
                                        'overtime_minutes' => ($parent->overtime_minutes ?? 0) + $overtimeMinutes,
                                        'overtime_pay' => ($parent->overtime_pay ?? 0) + $overtimePay,
                                        'final_salary' => ($parent->base_salary ?? 0) - ($parent->late_penalty ?? 0) + (($parent->overtime_pay ?? 0) + $overtimePay),
                                    ]);
                                }
                            }
                        }

                        // ✅ KALAU TIPE TELAT DAN DIAPPROVE → STATUS APPROVED
                        $updateData = [
                            'status_approval' => 'approved',
                            'hrd_approval_status' => 'approved',
                            'approved_by' => auth()->id(),
                            'approved_at' => now(),
                            'workflow_status' => $workflowStatus,
                            'rejected_by' => null,
                            'rejected_at' => null,
                            'overtime_minutes' => $overtimeMinutes,
                            'overtime_pay' => $overtimePay,
                            'final_salary' => $newFinalSalary,
                        ];

                        if (strtolower($absensi->tipe ?? '') === 'telat') {
                            // Tipe tetap telat di child, tapi parent sudah direset
                            $updateData['tipe'] = 'telat';

                            Log::info('✅ [TELAT APPROVED] Parent record updated', [
                                'id' => $absensi->id,
                                'parent_id' => $absensi->parent_id,
                            ]);
                        }

                        $absensi->update($updateData);

                        Log::info('✅ [APPROVED] Attendance/Overtime record updated', [
                            'id' => $absensi->id,
                            'final_salary' => $newFinalSalary,
                        ]);

                        // Notifikasi
                        $this->createApprovalNotification([
                            'user_id' => $absensi->user_id,
                            'title' => 'Pengajuan '.ucfirst($submissionType).' Disetujui ✅',
                            'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                            'type' => "{$submissionType}_approved",
                            'target_page' => $targetPage,
                            'target_id' => $absensi->id,
                        ]);

                        ActivityLog::log('Approve Pengajuan Final', "Pengajuan ID: {$absensi->id} dari {$absensi->user->name} (Gaji Dihitung)", "Persetujuan final oleh: {$currentApprover}");
                    });
                }

                $this->recordApprovalLog($absensi, 'approved', $request->input('catatan_admin'));

                return back()->with('success', 'Berhasil disetujui.');
            }

            return back()->with('error', 'Aksi tidak valid.');
        });
    }

    public function handleMobileAction(
        Request $request,
        Absensi $absensi,
        string $action,
        ?string $note,
    ) {
        $this->ensureDecisionApprover($absensi);
        if ($action === 'approve' && ! $this->hasValidOvertimeInterval($absensi)) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan lembur tidak dapat disetujui karena jam selesai harus setelah jam mulai.',
            ], 422);
        }
        if ($action === 'approve' && ($leaveError = $this->annualLeaveApprovalError($absensi))) {
            return response()->json(['success' => false, 'message' => $leaveError], 422);
        }

        $before = match (strtolower((string) ($absensi->hrd_approval_status ?? $absensi->status_approval))) {
            'menunggu', 'waiting' => 'pending',
            default => $absensi->hrd_approval_status ?? $absensi->status_approval,
        };
        $request->merge(['catatan_admin' => $note]);
        $this->handleAction($request, $absensi, $action);
        $fresh = $absensi->fresh();
        $status = $fresh?->hrd_approval_status ?? $fresh?->status_approval;
        if ($status === $before || $status === 'pending') {
            return response()->json([
                'success' => false,
                'message' => session('error', 'Pengajuan tidak dapat diproses.'),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $action === 'approve' ? 'Pengajuan berhasil disetujui.' : 'Pengajuan berhasil ditolak.',
            'data' => [
                'id' => $fresh->id,
                'status_before' => $before,
                'status' => $status,
            ],
        ]);
    }

    private function recordApprovalLog(Absensi $absensi, string $action, ?string $note): void
    {
        ApprovalLog::query()->create([
            'approver_id' => auth()->id(),
            'subject_type' => 'absensi',
            'subject_id' => $absensi->id,
            'action' => $action,
            'note' => $note,
            'acted_at' => now(),
            'status_before' => 'pending',
            'status_after' => $action,
            'details' => [
                'submission_type' => $absensi->submission_type,
                'tipe' => $absensi->tipe,
                'status' => $absensi->status,
            ],
        ]);
    }

    private function ensureDecisionApprover(Absensi $absensi): void
    {
        $user = auth()->user();
        abort_unless(
            $user?->role === 'hrd'
                || ($user?->role === 'admin' && $absensi->user?->role === 'hrd'),
            403,
        );
    }

    private function createApprovalNotification(array $attributes): void
    {
        try {
            Notification::query()->create($attributes);
        } catch (\Throwable $exception) {
            Log::warning('Gagal mengirim notifikasi approval.', [
                'user_id' => $attributes['user_id'] ?? null,
                'target_id' => $attributes['target_id'] ?? null,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function determineResubmitLevel($rejectedBy, $workflowStatus)
    {
        return 1;
    }

    private function resetWorkflowFromLevel($workflow, $startLevel, $employment)
    {
        return ['hrd' => 'pending'];
    }

    public function handleBulkAction(Request $request)
    {
        $this->ensureHrdApprover();
        $ids = $request->input('ids', []);

        if (empty($ids)) {
            return back()->with('error', 'Tidak ada data yang dipilih.');
        }

        $count = 0;
        $invalidOvertimeCount = 0;
        $invalidAnnualLeaveCount = 0;
        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id): string {
                $absensi = Absensi::query()->with('user')->lockForUpdate()->find($id);
                if (! $absensi
                    || ($absensi->hrd_approval_status ?? $absensi->status_approval) !== 'pending'
                    || (int) $absensi->user_id === (int) auth()->id()) {
                    return 'skip';
                }
                User::query()->whereKey($absensi->user_id)->lockForUpdate()->first();
                if (! $this->hasValidOvertimeInterval($absensi)) {
                    return 'invalid_overtime';
                }
                if (! $this->approveSingleRecord($absensi)) {
                    return 'invalid_leave';
                }
                $this->recordApprovalLog($absensi, 'approved', null);

                return 'approved';
            });

            if ($result === 'approved') {
                $count++;
            } elseif ($result === 'invalid_overtime') {
                $invalidOvertimeCount++;
            } elseif ($result === 'invalid_leave') {
                $invalidAnnualLeaveCount++;
            }
        }

        $response = back()->with('success', "Berhasil menyetujui {$count} pengajuan sekaligus.");
        if ($invalidOvertimeCount > 0) {
            $response->with(
                'error',
                "{$invalidOvertimeCount} pengajuan lembur dilewati karena jam selesai harus setelah jam mulai.",
            );
        }
        if ($invalidAnnualLeaveCount > 0) {
            $response->with(
                'error',
                "{$invalidAnnualLeaveCount} pengajuan Cuti Tahunan dilewati karena karyawan belum berhak atau sisa kuota tidak cukup.",
            );
        }

        return $response;
    }

    private function annualLeaveApprovalError(Absensi $absensi): ?string
    {
        if ($absensi->submission_type !== 'cuti_tahunan') {
            return null;
        }

        $user = $absensi->user;
        $user->synchronizeAnnualLeaveBalance();
        if (! $user->isEligibleForAnnualLeave()) {
            return 'Cuti Tahunan tidak dapat disetujui sebelum karyawan genap satu tahun kerja dan tanggal mulai kerja tercatat.';
        }

        if ($user->annualLeaveRemaining() < (int) $absensi->hari_potong_cuti) {
            return 'Sisa kuota cuti tidak cukup untuk menyetujui pengajuan ini.';
        }

        return null;
    }

    private function hasValidOvertimeInterval(Absensi $absensi): bool
    {
        if (strtolower($absensi->tipe ?? '') !== 'lembur'
            || ! $absensi->lembur_start
            || ! $absensi->lembur_end) {
            return true;
        }

        return Carbon::parse($absensi->lembur_end)
            ->greaterThan(Carbon::parse($absensi->lembur_start));
    }

    private function approveSingleRecord(Absensi $absensi)
    {
        User::query()->whereKey($absensi->user_id)->lockForUpdate()->first();
        if ($this->annualLeaveApprovalError($absensi)) {
            return false;
        }

        $userTipe = $absensi->user->work_location ?? 'office';
        $currentApprover = 'HRD';
        $workflowKey = 'hrd';

        $workflowStatus = ['hrd' => 'pending'];

        $workflowStatus[$workflowKey] = 'approved';
        $submissionType = $absensi->tipe ?? 'absensi';
        $targetPageMap = [
            'lembur' => '/lembur_detail',
            'sakit' => '/sakit_detail',
            'izin' => '/izin_detail',
            'absensi' => '/absensi_detail',
        ];
        $targetPage = $targetPageMap[$submissionType] ?? '/absensi';

        // HRD is the only approval level.
        $isLeaveType = in_array(strtolower($absensi->status ?? ''), ['izin', 'sakit']) ||
                           in_array(strtolower($absensi->tipe ?? ''), ['izin', 'sakit']);

        if ($isLeaveType) {
            DB::transaction(function () use ($absensi, $workflowStatus, $currentApprover, $submissionType, $targetPage) {
                // Cek jika izin pulang cepat
                $updateData = [
                    'status_approval' => 'approved',
                    'hrd_approval_status' => 'approved',
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                    'workflow_status' => $workflowStatus,
                    'rejected_by' => null,
                    'rejected_at' => null,
                    'overtime_minutes' => 0,
                    'overtime_pay' => 0,
                ];

                if ($absensi->submission_type === 'izin_pulang_cepat' && $absensi->jam_pulang_rencana) {
                    $checkIn = Carbon::parse($absensi->check_in_at);
                    $checkOut = Carbon::parse($absensi->check_in_at)->setTimeFromTimeString($absensi->jam_pulang_rencana);

                    $updateData['check_out_at'] = $checkOut;

                    $isWeekend = Absensi::isWeekend($checkIn);
                    $kategori = $absensi->user->kategori_absensi ?? 'organik';
                    $lateMinutes = $absensi->late_minutes ?? 0;

                    $salaryData = Absensi::calculateSalary(
                        $lateMinutes,
                        'hadir',
                        null,
                        $isWeekend,
                        $checkIn,
                        $checkOut,
                        $kategori,
                        $absensi->catatan_admin === 'AUTO_CHECKOUT_LUPA_ABSEN',
                        $absensi->user->dailyRateAt($checkIn),
                    );

                    $updateData['base_salary'] = $salaryData['base_salary'];
                    $updateData['late_penalty'] = $salaryData['late_penalty'];
                    $updateData['final_salary'] = $salaryData['final_salary'];
                } else {
                    $updateData['base_salary'] = 0;
                    $updateData['late_penalty'] = 0;
                    $updateData['final_salary'] = 0;
                }

                $absensi->update($updateData);

                $user = User::find($absensi->user_id);
                if ($user && $absensi->parent_id === null && $absensi->hari_potong_cuti > 0) {
                    $hariCuti = $absensi->hari_potong_cuti;
                    $user->update([
                        'sisa_cuti' => $user->sisa_cuti - $hariCuti,
                        'total_cuti_diambil' => $user->total_cuti_diambil + $hariCuti,
                    ]);
                    Log::info('✅ [CUTI] Berhasil potong saldo (bulk approval)', [
                        'user' => $user->name,
                        'submission_type' => $absensi->submission_type,
                        'hari' => $hariCuti,
                    ]);
                }

                if ($absensi->children()->exists()) {
                    $absensi->children()->update([
                        'status_approval' => 'approved',
                        'hrd_approval_status' => 'approved',
                        'approved_by' => auth()->id(),
                        'workflow_status' => $workflowStatus,
                        'current_approval_level' => $absensi->current_approval_level,
                        'approved_at' => now(),
                        'rejected_by' => null,
                        'rejected_at' => null,
                        'base_salary' => 0,
                        'late_penalty' => 0,
                        'final_salary' => 0,
                    ]);
                }

                $this->createApprovalNotification([
                    'user_id' => $absensi->user_id,
                    'title' => 'Pengajuan '.ucfirst($submissionType).' Disetujui ✅',
                    'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                    'type' => "{$submissionType}_approved",
                    'target_page' => $targetPage,
                    'target_id' => $absensi->id,
                ]);

                ActivityLog::log('Approve Pengajuan Final (Bulk)', "Pengajuan ID: {$absensi->id}", "Persetujuan final oleh: {$currentApprover}");
            });
        } else {
            // HADIR/LEMBUR
            $idKaryawan = $absensi->user->id_karyawan ?? '';
            $kategori = strtolower($absensi->user->employment_type ?? 'organik');
            if (strpos($idKaryawan, 'CS-AMB') === 0) {
                $kategori = 'borongan';
            } elseif (strpos($idKaryawan, 'MG-AMB') === 0) {
                $kategori = 'magang';
            } elseif (strpos($idKaryawan, 'AMB') === 0) {
                $kategori = 'freelance';
            }

            if ($absensi->base_salary === null) {
                $salaryData = Absensi::calculateSalary(
                    $absensi->late_minutes ?? 0,
                    $absensi->status,
                    $absensi->tipe,
                    false,
                    $absensi->check_in_at,
                    $absensi->check_out_at,
                    $kategori,
                    $absensi->catatan_admin === 'AUTO_CHECKOUT_LUPA_ABSEN',
                    $absensi->user->dailyRateAt($absensi->check_in_at),
                );
                $absensi->base_salary = $salaryData['base_salary'];
                $absensi->late_penalty = $salaryData['late_penalty'];
                $absensi->save();
                $absensi->refresh();
            }

            $overtimePay = 0;
            $overtimeMinutes = 0;
            if (strtolower($absensi->tipe ?? '') === 'lembur' && $absensi->lembur_start && $absensi->lembur_end) {
                $overtimeData = Absensi::calculateOvertimeFromInput($absensi->lembur_start, $absensi->lembur_end, (bool) $absensi->lembur_rest, (bool) $absensi->is_weekend_overtime);
                $overtimeMinutes = $overtimeData['minutes'];
                $overtimePay = $overtimeData['pay'];
            }

            $gajiPokok = $absensi->base_salary ?? 0;
            $potongan = $absensi->late_penalty ?? 0;
            $newFinalSalary = ($gajiPokok - $potongan) + $overtimePay;

            DB::transaction(function () use ($absensi, $workflowStatus, $overtimeMinutes, $overtimePay, $newFinalSalary, $currentApprover, $submissionType, $targetPage) {
                $updateData = [
                    'status_approval' => 'approved',
                    'hrd_approval_status' => 'approved',
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                    'workflow_status' => $workflowStatus,
                    'rejected_by' => null,
                    'rejected_at' => null,
                    'overtime_minutes' => $overtimeMinutes,
                    'overtime_pay' => $overtimePay,
                    'final_salary' => $newFinalSalary,
                ];

                if (strtolower($absensi->tipe ?? '') === 'telat') {
                    $checkInDate = Carbon::parse($absensi->check_in_at)->format('Y-m-d');
                    $updateData['check_in_at'] = $checkInDate.' 08:00:00';
                    $updateData['late_minutes'] = 0;
                    $updateData['rounded_late_minutes'] = 0;
                    $updateData['late_penalty'] = 0;
                    $updateData['tipe'] = null;
                    $updateData['final_salary'] = $absensi->base_salary ?? $newFinalSalary;
                }

                $absensi->update($updateData);

                $this->createApprovalNotification([
                    'user_id' => $absensi->user_id,
                    'title' => 'Pengajuan '.ucfirst($submissionType).' Disetujui ✅',
                    'message' => "Pengajuan kamu telah disetujui penuh oleh $currentApprover.",
                    'type' => "{$submissionType}_approved",
                    'target_page' => $targetPage,
                    'target_id' => $absensi->id,
                ]);

                ActivityLog::log('Approve Pengajuan Final (Bulk)', "Pengajuan ID: {$absensi->id}", "Persetujuan final oleh: {$currentApprover}");
            });
        }

        return true;
    }
}
