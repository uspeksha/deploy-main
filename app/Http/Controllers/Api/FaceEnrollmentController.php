<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FaceEnrollment;
use App\Services\FaceEnrollmentRetentionService;
use App\Services\FaceRecognitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

class FaceEnrollmentController extends Controller
{
    public function show(FaceEnrollmentRetentionService $retention): JsonResponse
    {
        $enrollment = FaceEnrollment::query()->whereBelongsTo(Auth::user())->first();
        if ($enrollment) {
            $retention->expireIfStale($enrollment);
            $enrollment->refresh();
        }

        return response()->json([
            'data' => [
                'status' => $enrollment?->status ?? 'not_registered',
                'consented_at' => $enrollment?->consented_at?->toIso8601String(),
                'submitted_at' => $enrollment?->submitted_at?->toIso8601String(),
                'review_notes' => $enrollment?->status === 'rejected' ? $enrollment->review_notes : null,
                'enforcement_enabled' => (bool) config('face_verification.enforcement_enabled')
                    || $enrollment?->status === 'approved',
            ],
        ]);
    }

    public function enroll(
        Request $request,
        FaceRecognitionService $recognition,
        FaceEnrollmentRetentionService $retention,
    ): JsonResponse {
        $request->validate([
            'foto' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
            'consent' => ['required', 'accepted'],
            'consent_version' => ['required', 'string', 'in:'.config('face_verification.consent_version')],
        ]);

        $user = Auth::user();
        $enrollment = FaceEnrollment::query()->whereBelongsTo($user)->first();
        if ($enrollment) {
            $retention->expireIfStale($enrollment);
            $enrollment->refresh();
        }
        if ($enrollment?->status === 'approved') {
            return response()->json(['message' => 'Wajah Anda sudah terdaftar.'], 409);
        }
        if ($enrollment?->status === 'pending') {
            return response()->json(['message' => 'Pendaftaran wajah Anda masih menunggu pemeriksaan HR.'], 409);
        }

        try {
            $face = $recognition->extractEmbedding($request->file('foto'));
        } catch (ProcessTimedOutException $exception) {
            report($exception);

            return response()->json(['message' => 'Pemeriksaan wajah sedang sibuk. Silakan coba lagi.'], 503);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Pemeriksaan wajah tidak tersedia. Silakan hubungi HR.'], 503);
        }

        if ($face['status'] === 'no_face') {
            throw ValidationException::withMessages([
                'foto' => 'Wajah tidak terdeteksi. Ambil selfie dengan wajah terlihat jelas.',
            ]);
        }
        if ($face['status'] === 'multiple_faces') {
            throw ValidationException::withMessages([
                'foto' => 'Terdeteksi lebih dari satu wajah. Pastikan hanya wajah Anda yang terlihat.',
            ]);
        }
        if ($face['status'] !== 'ok') {
            return response()->json(['message' => 'Foto tidak dapat diperiksa. Coba ambil selfie baru.'], 422);
        }

        $enrollment = FaceEnrollment::query()->updateOrCreate(
            ['user_id' => $user->getKey()],
            [
                'status' => 'pending',
                'consent_version' => config('face_verification.consent_version'),
                'consented_at' => now(),
                'consent_withdrawn_at' => null,
                'model_version' => FaceRecognitionService::MODEL_VERSION,
                'template' => $face['embedding'],
                'photo_ciphertext' => $request->file('foto')->getContent(),
                'photo_mime' => $request->file('foto')->getMimeType(),
                'submitted_at' => now(),
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_notes' => null,
            ],
        );

        return response()->json([
            'message' => 'Pendaftaran wajah dikirim dan sedang menunggu pemeriksaan HR.',
            'data' => ['status' => $enrollment->status],
        ], 202);
    }

    public function withdraw(): JsonResponse
    {
        $enrollment = FaceEnrollment::query()->whereBelongsTo(Auth::user())->first();
        if (! $enrollment) {
            return response()->json(['message' => 'Belum ada data wajah yang terdaftar.'], 404);
        }

        $enrollment->update([
            'status' => 'withdrawn',
            'consent_withdrawn_at' => now(),
            'template' => null,
            'photo_ciphertext' => null,
            'photo_mime' => null,
            'review_notes' => null,
        ]);

        return response()->json([
            'message' => 'Persetujuan dicabut dan template wajah dihapus. Hubungi HR untuk absensi manual.',
            'data' => ['status' => 'withdrawn'],
        ]);
    }
}
