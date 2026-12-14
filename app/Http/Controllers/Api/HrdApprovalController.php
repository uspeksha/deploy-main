<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Admin\ApprovalController as LegacyApprovalController;
use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\ApprovalLog;
use App\Models\AttendanceCorrection;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class HrdApprovalController extends Controller
{
    private const PAGE_SIZE = 20;

    public function index(Request $request): JsonResponse
    {
        $this->authorizeReviewer();

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'cancelled'])],
            'type' => ['nullable', Rule::in(['all', 'izin', 'sakit', 'cuti', 'lembur', 'attendance_correction'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'employee' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $attendance = $this->attendanceSubmissions($filters);
        $corrections = $this->correctionSubmissions($filters);
        if ($request->user()->role === 'admin') {
            $attendance->where('u.role', 'hrd');
            $corrections->where('u.role', 'hrd');
        }
        $union = $attendance->unionAll($corrections);
        $paginator = DB::query()
            ->fromSub($union, 'approval_requests')
            ->orderByDesc('submitted_at')
            ->orderBy('subject_type')
            ->orderByDesc('subject_id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        $pendingAttendance = $this->attendanceSubmissions(['status' => 'pending'])
            ->where('a.user_id', '!=', $request->user()->id);
        $pendingCorrections = $this->correctionSubmissions(['status' => 'pending'])
            ->where('c.user_id', '!=', $request->user()->id);
        if ($request->user()->role === 'admin') {
            $pendingAttendance->where('u.role', 'hrd');
            $pendingCorrections->where('u.role', 'hrd');
        }
        $pendingCount = $pendingAttendance->count() + $pendingCorrections->count();

        $items = collect($paginator->items())->map(function (object $item) use ($request): object {
            $item->is_own_request = (int) $item->user_id === (int) $request->user()->id;

            return $item;
        });

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'pending_count' => $pendingCount,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, string $type, int $id): JsonResponse
    {
        $item = $this->findSubject($type, $id);
        $ownerRole = $item['user']['role'] ?? null;
        $this->authorizeReviewer($ownerRole);
        $item['is_own_request'] = (int) ($item['user']['id'] ?? 0) === (int) $request->user()->id;

        return response()->json([
            'success' => true,
            'data' => $item,
        ]);
    }

    public function decide(Request $request, string $type, int $id): JsonResponse
    {
        $this->authorizeReviewer();
        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['required_if:action,reject', 'nullable', 'string', 'min:5', 'max:2000'],
        ]);

        if ($type === 'absensi') {
            $absensi = Absensi::query()->findOrFail($id);
            $this->authorizeReviewer($absensi->user()->value('role'));
            $legacyController = app(LegacyApprovalController::class);

            return $legacyController->handleMobileAction(
                $request,
                $absensi,
                $validated['action'],
                $validated['note'] ?? null,
            );
        }

        if ($type !== 'attendance_correction') {
            abort(404);
        }

        $this->authorizeReviewer(AttendanceCorrection::query()->findOrFail($id)->user()->value('role'));

        return $this->decideCorrection(
            $request,
            $id,
            $validated['action'],
            $validated['note'] ?? null,
        );
    }

    public function bulkApprove(Request $request): JsonResponse
    {
        $this->authorizeReviewer();
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.type' => ['required', Rule::in(['absensi', 'attendance_correction'])],
            'items.*.id' => ['required', 'integer', 'min:1'],
        ]);

        $results = [];
        foreach ($validated['items'] as $item) {
            try {
                if ($item['type'] === 'absensi') {
                    $absensi = Absensi::query()->with('user')->findOrFail($item['id']);
                    $this->authorizeReviewer($absensi->user?->role);
                    $response = app(LegacyApprovalController::class)->handleMobileAction(
                        $request,
                        $absensi,
                        'approve',
                        null,
                    );
                } else {
                    $correction = AttendanceCorrection::query()->with('user')->findOrFail($item['id']);
                    $this->authorizeReviewer($correction->user?->role);
                    $response = $this->decideCorrection($request, $item['id'], 'approve', null);
                }
                $results[] = [
                    'type' => $item['type'],
                    'id' => $item['id'],
                    'success' => $response->getStatusCode() < 400,
                    'status_code' => $response->getStatusCode(),
                ];
            } catch (ModelNotFoundException) {
                $results[] = [
                    'type' => $item['type'],
                    'id' => $item['id'],
                    'success' => false,
                    'message' => 'Pengajuan tidak ditemukan.',
                ];
            } catch (HttpExceptionInterface $exception) {
                $results[] = [
                    'type' => $item['type'],
                    'id' => $item['id'],
                    'success' => false,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        $successCount = count(array_filter($results, fn (array $result): bool => $result['success']));

        return response()->json([
            'success' => $successCount > 0,
            'message' => "Berhasil menyetujui {$successCount} dari ".count($results).' pengajuan.',
            'data' => $results,
        ]);
    }

    public function storeCorrection(Request $request): JsonResponse
    {
        abort_unless(config('hr.mobile_approvals_enabled'), 404);
        abort_unless(in_array($request->user()->role, ['user', 'hrd'], true), 403);
        $validated = $request->validate([
            'absensi_id' => ['required', 'integer', 'exists:absensis,id'],
            'requested_check_in' => ['nullable', 'date', 'required_without:requested_check_out'],
            'requested_check_out' => ['nullable', 'date', 'required_without:requested_check_in'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $correction = DB::transaction(function () use ($request, $validated): AttendanceCorrection {
            $absensi = Absensi::query()->lockForUpdate()->findOrFail($validated['absensi_id']);
            abort_unless((int) $absensi->user_id === (int) $request->user()->id, 404);
            abort_if(
                $absensi->corrections()->where('status', 'pending')->exists(),
                409,
                'Sudah ada koreksi yang menunggu untuk absensi ini.',
            );

            return AttendanceCorrection::query()->create([
                'user_id' => $request->user()->id,
                'absensi_id' => $absensi->id,
                'requested_check_in' => $validated['requested_check_in'] ?? null,
                'requested_check_out' => $validated['requested_check_out'] ?? null,
                'reason' => trim($validated['reason']),
                'status' => 'pending',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan koreksi absensi berhasil dikirim ke HRD.',
            'data' => ['id' => $correction->id, 'status' => $correction->status],
        ], 201);
    }

    public function cancelOwnRequest(Request $request, string $type, int $id): JsonResponse
    {
        abort_unless(config('hr.mobile_approvals_enabled'), 404);
        abort_unless(in_array($type, ['absensi', 'attendance_correction'], true), 404);

        $historyType = $type === 'absensi' ? 'absensi' : 'attendance_correction';
        $result = DB::transaction(function () use ($request, $type, $id): array {
            if ($type === 'absensi') {
                $subject = Absensi::query()->lockForUpdate()->findOrFail($id);
                abort_unless((int) $subject->user_id === (int) $request->user()->id, 404);
                $before = $this->normalizeStatus(
                    (string) ($subject->hrd_approval_status ?? $subject->status_approval),
                );
                abort_unless($before === 'pending', 409, 'Pengajuan sudah diproses sebelumnya.');
                $subject->forceFill(['hrd_approval_status' => 'cancelled'])->save();
            } else {
                $subject = AttendanceCorrection::query()->lockForUpdate()->findOrFail($id);
                abort_unless((int) $subject->user_id === (int) $request->user()->id, 404);
                $before = $this->normalizeStatus($subject->status);
                abort_unless($before === 'pending', 409, 'Pengajuan sudah diproses sebelumnya.');
                $subject->forceFill(['status' => 'cancelled'])->save();
            }

            ApprovalLog::query()->create([
                'approver_id' => $request->user()->id,
                'subject_type' => $type === 'absensi' ? 'absensi' : 'attendance_correction',
                'subject_id' => $id,
                'action' => 'cancelled',
                'note' => null,
                'acted_at' => now(),
                'status_before' => $before,
                'status_after' => 'cancelled',
            ]);

            return ['before' => $before];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $id,
                'type' => $historyType,
                'status_before' => $result['before'],
                'status' => 'cancelled',
            ],
        ]);
    }

    private function attendanceSubmissions(array $filters): Builder
    {
        $query = DB::table('absensis as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->selectRaw("
                'absensi' as subject_type,
                a.id as subject_id,
                a.user_id,
                u.name as employee_name,
                CASE
                    WHEN lower(coalesce(a.submission_type, '')) LIKE 'cuti_%'
                      OR lower(coalesce(a.submission_type, '')) IN ('change_off', 'unpaid_leave') THEN 'cuti'
                    WHEN lower(coalesce(a.tipe, '')) = 'lembur' THEN 'lembur'
                    WHEN lower(coalesce(a.status, '')) = 'sakit'
                      OR lower(coalesce(a.tipe, '')) = 'sakit' THEN 'sakit'
                    ELSE 'izin'
                END as request_type,
                CASE lower(coalesce(a.hrd_approval_status, a.status_approval))
                    WHEN 'menunggu' THEN 'pending'
                    WHEN 'waiting' THEN 'pending'
                    WHEN 'disetujui' THEN 'approved'
                    WHEN 'ditolak' THEN 'rejected'
                    WHEN 'canceled' THEN 'cancelled'
                    WHEN 'dibatalkan' THEN 'cancelled'
                    ELSE lower(coalesce(a.hrd_approval_status, a.status_approval))
                END as status,
                a.check_in_at as starts_at,
                a.end_date as ends_at,
                coalesce(a.keterangan_izin_sakit, a.lembur_keterangan, a.catatan_admin) as reason,
                a.file_bukti as attachment,
                a.check_in_at,
                a.check_out_at,
                a.created_at as submitted_at
            ")
            ->where(function ($query) {
                $query->whereIn(DB::raw('lower(coalesce(a.status, \'\'))'), ['izin', 'sakit'])
                    ->orWhereIn(DB::raw('lower(coalesce(a.tipe, \'\'))'), [
                        'izin', 'sakit', 'lembur', 'telat', 'koreksi lupa absen',
                        'koreksi_lupa_absen',
                    ])
                    ->orWhereRaw("lower(coalesce(a.submission_type, '')) LIKE 'cuti_%'")
                    ->orWhereIn(DB::raw('lower(coalesce(a.submission_type, \'\'))'), ['change_off', 'unpaid_leave']);
            })
            ->where(function ($query) {
                $query->whereNull('a.parent_id')
                    ->orWhereIn(DB::raw('lower(coalesce(a.tipe, \'\'))'), ['telat', 'lembur']);
            });

        $this->applyFilters($query, $filters, 'a', 'u', 'a.check_in_at');

        return $query;
    }

    private function correctionSubmissions(array $filters): Builder
    {
        $query = DB::table('attendance_corrections as c')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->selectRaw("
                'attendance_correction' as subject_type,
                c.id as subject_id,
                c.user_id,
                u.name as employee_name,
                'attendance_correction' as request_type,
                CASE lower(c.status)
                    WHEN 'menunggu' THEN 'pending'
                    WHEN 'waiting' THEN 'pending'
                    WHEN 'disetujui' THEN 'approved'
                    WHEN 'ditolak' THEN 'rejected'
                    WHEN 'canceled' THEN 'cancelled'
                    WHEN 'dibatalkan' THEN 'cancelled'
                    ELSE lower(c.status)
                END as status,
                coalesce(c.requested_check_in, a.check_in_at) as starts_at,
                coalesce(c.requested_check_out, a.check_out_at) as ends_at,
                c.reason,
                null as attachment,
                a.check_in_at,
                a.check_out_at,
                c.created_at as submitted_at
            ")
            ->join('absensis as a', 'a.id', '=', 'c.absensi_id');

        $this->applyFilters($query, $filters, 'c', 'u', 'a.check_in_at');
        if (($filters['type'] ?? 'all') !== 'all'
            && ($filters['type'] ?? null) !== 'attendance_correction') {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    private function applyFilters(Builder $query, array $filters, string $subjectAlias, string $userAlias, string $dateColumn): void
    {
        $statusExpression = $this->statusExpression($subjectAlias);
        if (! empty($filters['status'])) {
            $query->whereRaw($statusExpression.' = ?', [$filters['status']]);
        } else {
            $query->whereIn(
                DB::raw($statusExpression),
                ['pending', 'approved', 'rejected', 'cancelled'],
            );
        }

        if (! empty($filters['from'])) {
            $query->whereDate($dateColumn, '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate($dateColumn, '<=', $filters['to']);
        }
        if (! empty($filters['employee'])) {
            $query->where($userAlias.'.name', 'like', '%'.$filters['employee'].'%');
        }
        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            if ($subjectAlias === 'c') {
                if ($filters['type'] !== 'attendance_correction') {
                    $query->whereRaw('1 = 0');
                }
            } elseif ($filters['type'] === 'attendance_correction') {
                $query->whereRaw('1 = 0');
            } elseif ($filters['type'] === 'cuti') {
                $query->where(function ($query) {
                    $query->whereRaw("lower(coalesce(a.submission_type, '')) LIKE 'cuti_%'")
                        ->orWhereIn(DB::raw('lower(coalesce(a.submission_type, \'\'))'), ['change_off', 'unpaid_leave']);
                });
            } elseif ($filters['type'] === 'sakit') {
                $query->where(function ($query) {
                    $query->whereRaw("lower(coalesce(a.status, '')) = 'sakit'")
                        ->orWhereRaw("lower(coalesce(a.tipe, '')) = 'sakit'");
                });
            } elseif ($filters['type'] === 'izin') {
                $query->whereRaw("lower(coalesce(a.submission_type, '')) NOT LIKE 'cuti_%'")
                    ->whereNotIn(DB::raw('lower(coalesce(a.submission_type, \'\'))'), ['change_off', 'unpaid_leave'])
                    ->whereRaw("lower(coalesce(a.status, '')) != 'sakit'")
                    ->whereRaw("lower(coalesce(a.tipe, '')) != 'sakit'");
            } else {
                $query->whereRaw("lower(coalesce(a.tipe, '')) = ?", [$filters['type']]);
            }
        }
    }

    private function findSubject(string $type, int $id): array
    {
        if ($type === 'absensi') {
            $record = Absensi::query()->with(['user', 'parent', 'children'])
                ->findOrFail($id);
            abort_unless($this->isApprovalSubmission($record), 404);
            $subjectType = 'absensi';
            $data = [
                'id' => $record->id,
                'user' => $this->employeeSummary($record->user),
                'type' => $record->submission_type ?? $record->tipe ?? $record->status,
                'status' => $this->normalizeStatus(
                    (string) ($record->hrd_approval_status ?? $record->status_approval),
                ),
                'approved_by' => $record->approved_by,
                'approved_at' => $record->approved_at?->toIso8601String(),
                'date' => $record->check_in_at?->toIso8601String(),
                'end_date' => $record->end_date?->toDateString(),
                'reason' => $record->keterangan_izin_sakit
                    ?? $record->lembur_keterangan
                    ?? $record->keterangan
                    ?? $record->catatan_admin,
                'attachment' => $record->file_bukti,
                'check_in_at' => $record->check_in_at?->toIso8601String(),
                'check_out_at' => $record->check_out_at?->toIso8601String(),
                'lembur_start' => $record->lembur_start?->toIso8601String(),
                'lembur_end' => $record->lembur_end?->toIso8601String(),
                'created_at' => $record->created_at?->toIso8601String(),
            ];
        } elseif ($type === 'attendance_correction') {
            $record = AttendanceCorrection::query()->with(['user', 'absensi'])->findOrFail($id);
            $subjectType = 'attendance_correction';
            $data = [
                'id' => $record->id,
                'user' => $this->employeeSummary($record->user),
                'type' => 'attendance_correction',
                'status' => $this->normalizeStatus($record->status),
                'approved_by' => $record->approved_by,
                'approved_at' => $record->approved_at?->toIso8601String(),
                'date' => $record->absensi?->check_in_at?->toIso8601String(),
                'reason' => $record->reason,
                'requested_check_in' => $record->requested_check_in?->toIso8601String(),
                'requested_check_out' => $record->requested_check_out?->toIso8601String(),
                'current_check_in' => $record->absensi?->check_in_at?->toIso8601String(),
                'current_check_out' => $record->absensi?->check_out_at?->toIso8601String(),
                'created_at' => $record->created_at?->toIso8601String(),
            ];
        } else {
            abort(404);
        }

        $data['history'] = ApprovalLog::query()
            ->with('approver:id,name')
            ->where('subject_type', $subjectType)
            ->where('subject_id', $id)
            ->orderBy('acted_at')
            ->get()
            ->map(fn (ApprovalLog $log): array => [
                'action' => $log->action,
                'status_before' => $log->status_before,
                'status_after' => $log->status_after,
                'note' => $log->note,
                'details' => $log->details,
                'approver' => $log->approver?->name,
                'acted_at' => $log->acted_at?->toIso8601String(),
            ])->all();

        return $data;
    }

    private function decideCorrection(Request $request, int $id, string $action, ?string $note): JsonResponse
    {
        $this->authorizeReviewer(AttendanceCorrection::query()->findOrFail($id)->user()->value('role'));
        $result = DB::transaction(function () use ($request, $id, $action, $note): array {
            $correction = AttendanceCorrection::query()->lockForUpdate()->findOrFail($id);
            abort_if((int) $correction->user_id === (int) $request->user()->id, 403, 'Pengajuan sendiri tidak dapat diproses.');
            $statusBefore = $this->normalizeStatus($correction->status);
            abort_unless($statusBefore === 'pending', 409, 'Pengajuan sudah diproses sebelumnya.');

            $absensi = Absensi::query()->lockForUpdate()->findOrFail($correction->absensi_id);
            $before = [
                'status' => $statusBefore,
                'check_in_at' => $absensi->check_in_at?->toIso8601String(),
                'check_out_at' => $absensi->check_out_at?->toIso8601String(),
            ];
            $afterStatus = $action === 'approve' ? 'approved' : 'rejected';

            if ($action === 'approve') {
                $updates = [];
                if ($correction->requested_check_in) {
                    $updates['check_in_at'] = $correction->requested_check_in;
                }
                if ($correction->requested_check_out) {
                    $updates['check_out_at'] = $correction->requested_check_out;
                }
                if ($updates !== []) {
                    $absensi->forceFill($updates)->save();
                }
            }

            $correction->forceFill([
                'status' => $afterStatus,
                'approved_by' => $request->user()->id,
                'approved_at' => $action === 'approve' ? now() : null,
            ])->save();

            $after = [
                'status' => $afterStatus,
                'check_in_at' => $absensi->fresh()->check_in_at?->toIso8601String(),
                'check_out_at' => $absensi->fresh()->check_out_at?->toIso8601String(),
            ];
            ApprovalLog::query()->create([
                'approver_id' => $request->user()->id,
                'subject_type' => 'attendance_correction',
                'subject_id' => $correction->id,
                'action' => $afterStatus,
                'note' => $note,
                'acted_at' => now(),
                'status_before' => $before['status'],
                'status_after' => $afterStatus,
                'details' => ['before' => $before, 'after' => $after],
            ]);

            return [
                'correction' => $correction,
                'status_before' => $before['status'],
                'status_after' => $afterStatus,
            ];
        });

        try {
            Notification::query()->create([
                'user_id' => $result['correction']->user_id,
                'title' => 'Koreksi absensi '.($action === 'approve' ? 'disetujui' : 'ditolak'),
                'message' => $action === 'approve'
                    ? 'Pengajuan koreksi absensi kamu telah disetujui.'
                    : 'Pengajuan koreksi absensi kamu ditolak. Catatan: '.$note,
                'type' => 'attendance_correction_'.$result['status_after'],
                'target_page' => '/absensi',
                'target_id' => $result['correction']->absensi_id,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Gagal mengirim notifikasi keputusan koreksi absensi.', [
                'correction_id' => $id,
                'error' => $exception->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan berhasil '.($action === 'approve' ? 'disetujui.' : 'ditolak.'),
            'data' => [
                'id' => $id,
                'status_before' => $result['status_before'],
                'status' => $result['status_after'],
            ],
        ]);
    }

    private function isApprovalSubmission(Absensi $absensi): bool
    {
        return in_array(strtolower((string) $absensi->status), ['izin', 'sakit'], true)
            || in_array(strtolower((string) $absensi->tipe), [
                'izin', 'sakit', 'lembur', 'telat', 'koreksi lupa absen',
                'koreksi_lupa_absen',
            ], true)
            || str_starts_with(strtolower((string) $absensi->submission_type), 'cuti')
            || in_array(strtolower((string) $absensi->submission_type), ['change_off', 'unpaid_leave'], true);
    }

    private function normalizeStatus(string $status): string
    {
        return match (strtolower($status)) {
            'pending', 'menunggu', 'waiting' => 'pending',
            'approved', 'disetujui' => 'approved',
            'rejected', 'ditolak' => 'rejected',
            'cancelled', 'canceled', 'dibatalkan' => 'cancelled',
            default => strtolower($status),
        };
    }

    private function statusExpression(string $subjectAlias): string
    {
        if ($subjectAlias === 'a') {
            return "CASE lower(coalesce(a.hrd_approval_status, a.status_approval))
                WHEN 'menunggu' THEN 'pending'
                WHEN 'waiting' THEN 'pending'
                WHEN 'disetujui' THEN 'approved'
                WHEN 'ditolak' THEN 'rejected'
                WHEN 'canceled' THEN 'cancelled'
                WHEN 'dibatalkan' THEN 'cancelled'
                ELSE lower(coalesce(a.hrd_approval_status, a.status_approval))
            END";
        }

        return "CASE lower(c.status)
            WHEN 'menunggu' THEN 'pending'
            WHEN 'waiting' THEN 'pending'
            WHEN 'disetujui' THEN 'approved'
            WHEN 'ditolak' THEN 'rejected'
            WHEN 'canceled' THEN 'cancelled'
            WHEN 'dibatalkan' THEN 'cancelled'
            ELSE lower(c.status)
        END";
    }

    private function employeeSummary(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return $user->only(['id', 'name', 'email', 'id_karyawan', 'departemen', 'employment_type', 'role']);
    }

    private function authorizeReviewer(?string $requesterRole = null): void
    {
        abort_unless(config('hr.mobile_approvals_enabled'), 404);
        $reviewer = request()->user();
        abort_unless(
            $requesterRole === null
                ? in_array($reviewer?->role, ['hrd', 'admin'], true)
                : ($reviewer?->role === 'hrd'
                    || ($reviewer?->role === 'admin' && $requesterRole === 'hrd')),
            403,
        );
    }
}
