<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FaceEnrollment;
use App\Services\FaceEnrollmentRetentionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class FaceEnrollmentAdminController extends Controller
{
    public function index(FaceEnrollmentRetentionService $retention): View
    {
        abort_unless(Auth::user()?->role === 'hrd', 403);
        $retention->expirePendingEnrollments();

        $enrollments = FaceEnrollment::query()
            ->with(['user:id,name,email,id_karyawan,departemen'])
            ->where('status', 'pending')
            ->orderBy('submitted_at')
            ->paginate(25);

        return view('admin.face-enrollments.index', compact('enrollments'));
    }

    public function photo(FaceEnrollment $enrollment): Response
    {
        abort_unless(Auth::user()?->role === 'hrd', 403);
        abort_unless($enrollment->status === 'pending' && $enrollment->photo_ciphertext, 404);

        try {
            $photo = $enrollment->decryptedPhoto();
        } catch (Throwable $exception) {
            report($exception);
            abort(503, 'Foto pendaftaran tidak dapat dibuka.');
        }

        $mime = in_array($enrollment->photo_mime, ['image/jpeg', 'image/png'], true)
            ? $enrollment->photo_mime
            : 'application/octet-stream';

        return response($photo, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function decide(Request $request, FaceEnrollment $enrollment): RedirectResponse
    {
        abort_unless(Auth::user()?->role === 'hrd', 403);
        abort_unless($enrollment->status === 'pending', 404);

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'review_notes' => ['nullable', 'string', 'max:500', 'required_if:decision,rejected'],
        ]);

        $enrollment->update([
            'status' => $data['decision'],
            'template' => $data['decision'] === 'approved' ? $enrollment->template : null,
            'photo_ciphertext' => null,
            'photo_mime' => null,
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
            'review_notes' => $data['decision'] === 'rejected'
                ? trim((string) $data['review_notes'])
                : null,
        ]);

        return redirect()
            ->route('admin.face-enrollments.index')
            ->with('success', $data['decision'] === 'approved'
                ? 'Pendaftaran wajah disetujui. Foto sementara sudah dihapus.'
                : 'Pendaftaran ditolak. Foto sementara dan template sudah dihapus.');
    }
}
