<?php

// FILE: app/Http/Controllers/Api/AuthController.php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private function addAnnualLeaveSummary(User $user): User
    {
        $user->synchronizeAnnualLeaveBalance();
        $startDate = $user->annualLeaveStartDate();
        $eligibilityDate = $user->annualLeaveEligibilityDate();

        $user->setAttribute('tanggal_mulai_kerja', $startDate?->toDateString());
        $user->setAttribute('tanggal_berhak_cuti_tahunan', $eligibilityDate?->toDateString());
        $user->setAttribute('cuti_tahunan_eligible', $user->isEligibleForAnnualLeave());
        $user->setAttribute('sisa_cuti', $user->employment_type === 'organik'
            ? $user->annualLeaveRemaining()
            : null);
        $user->setAttribute('total_cuti_diambil', $user->employment_type === 'organik'
            ? (int) $user->total_cuti_diambil
            : null);
        $user->setAttribute('tahun_cuti', (int) $user->tahun_cuti);

        return $user;
    }

    /**
     * Handle user login.
     */
    public function login(Request $request)
    {
        try {
            $request->validate([
                'email' => 'required|string|email',
                'password' => 'required|string',
            ]);

            if (! Auth::attempt($request->only('email', 'password'))) {
                // JAWABAN SOPAN kalo email/pw salah
                return response()->json([
                    'message' => 'Email atau Password yang Anda masukkan salah.',
                ], 401);
            }

            $user = User::where('email', $request->email)->firstOrFail();
            if ($user->registration_status !== 'approved' || ! $user->is_active) {
                Auth::logout();

                $message = match (true) {
                    ! $user->is_active => 'Maaf, akun Anda sudah dinonaktifkan dan tidak dapat melakukan absensi. Silakan hubungi HRD jika merasa ini keliru.',
                    $user->registration_status === 'rejected' => 'Pendaftaran akun Anda ditolak. Silakan hubungi HRD.',
                    default => 'Akun Anda masih menunggu persetujuan HRD.',
                };

                return response()->json([
                    'message' => $message,
                ], 403);
            }

            $user = $this->addAnnualLeaveSummary($user);
            $token = $user->createToken('authToken')->plainTextToken;
            $user->profile_photo_url = $user->profilePhotoDisplayUrl();
            ActivityLog::log('Login User', "User: {$user->name}", 'User login via API.');

            return response()->json([

                'message' => 'Login successful',
                'user' => $user,
                'access_token' => $token,
                'token_type' => 'Bearer',
            ]);

        } catch (ValidationException $e) {
            // JARING 1: Kucing (Error Validasi)
            return response()->json([
                'message' => 'Data yang dimasukkan tidak valid.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            // JARING 2: Kulkas (Semua Error Lainnya)
            return response()->json([
                'message' => 'Terjadi kesalahan pada server.',
                'error_debug' => config('app.debug') ? $e->getMessage() : 'Silakan hubungi Admin.',
            ], 500);
        }
    }

    /**
     * Handle user logout.
     */
    public function logout(Request $request)
    {
        $accessToken = $request->user()->currentAccessToken();

        if ($request->bearerToken() !== null) {
            $accessToken->delete();
        } else {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => 'Successfully logged out',
        ]);
    }

    /**
     * Get the authenticated user.
     */
    public function user(Request $request)
    {
        $user = $this->addAnnualLeaveSummary($request->user());

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'employment_type' => $user->employment_type,
            'work_location' => $user->work_location,
            'id_karyawan' => $user->id_karyawan,
            'departemen' => $user->departemen,
            'role' => $user->role,
            'profile_photo_path' => $user->profile_photo_path,
            'profile_photo_url' => $user->profilePhotoDisplayUrl(),
            'is_admin' => $user->is_admin,
            // ✅ Data cuti (hanya organik, freelance null)
            'sisa_cuti' => $user->sisa_cuti,
            'total_cuti_diambil' => $user->total_cuti_diambil,
            'tahun_cuti' => $user->tahun_cuti,
            'tanggal_mulai_kerja' => $user->tanggal_mulai_kerja,
            'tanggal_berhak_cuti_tahunan' => $user->tanggal_berhak_cuti_tahunan,
            'cuti_tahunan_eligible' => $user->cuti_tahunan_eligible,
        ]);
    }

    /**
     * Update the user's employment type (organik/freelance).
     */
    public function updateEmploymentStatus(Request $request)
    {
        return $this->updateEmploymentType($request);
    }

    /**
     * Update the user's employment type (organik/freelance).
     */
    public function updateEmploymentType(Request $request)
    {
        if (! Auth::check()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        abort(403, 'Employment type changes must be managed by HRD.');
    }
}
