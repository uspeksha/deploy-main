<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\PayrollItem;
use App\Models\PayrollLatenessDetail;
use App\Models\PayrollPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EmployeePayrollController extends Controller
{
    /**
     * @return Builder<PayrollItem>
     */
    private function availableSlipsQuery(int $employeeId): Builder
    {
        return PayrollItem::query()
            ->where('user_id', $employeeId)
            ->where(function (Builder $query) use ($employeeId): void {
                $query->whereHas('period', fn ($periodQuery) => $periodQuery->where('status', PayrollPeriod::STATUS_PAID))
                    ->orWhere(function (Builder $query) use ($employeeId): void {
                        $query->whereHas('period', fn ($periodQuery) => $periodQuery->where('status', PayrollPeriod::STATUS_APPROVED))
                            ->whereExists(function ($notificationQuery) use ($employeeId): void {
                                $notificationQuery->selectRaw('1')
                                    ->from('notifications')
                                    ->whereColumn('notifications.target_id', 'payroll_items.id')
                                    ->where('notifications.user_id', $employeeId)
                                    ->where('notifications.type', 'payroll_slip');
                            });
                    });
            });
    }

    public function index(Request $request): JsonResponse
    {
        $items = $this->availableSlipsQuery((int) $request->user()->id)
            ->with('period:id,year,month,period_number,start_date,end_date,status,approved_at,paid_at,payment_reference')
            ->with('latenessDetails')
            ->orderByDesc('payroll_period_id')
            ->paginate(12);

        return response()->json([
            'success' => true,
            'data' => $items->getCollection()->map(function (PayrollItem $item): array {
                $isSigned = $item->signed_at !== null && $item->signature_path !== null;

                return [
                    'id' => $item->id,
                    'slip_number' => $item->slip_number,
                    'year' => $item->period->year,
                    'month' => $item->period->month,
                    'period_number' => $item->period->period_number,
                    'start_date' => $item->period->start_date->toDateString(),
                    'end_date' => $item->period->end_date->toDateString(),
                    'work_days' => $item->work_days,
                    'gross_pay' => $isSigned ? $item->gross_pay : null,
                    'late_deduction' => $isSigned ? $item->late_deduction : null,
                    'other_deductions' => $isSigned ? $item->other_deductions : null,
                    'net_pay' => $isSigned ? $item->net_pay : null,
                    'daily_details' => $isSigned ? $this->dailyBreakdown($item) : null,
                    'status' => $item->period->status,
                    'approved_at' => $item->period->approved_at?->toIso8601String(),
                    'paid_at' => $item->period->paid_at?->toIso8601String(),
                    'payment_reference' => $item->period->payment_reference,
                    'signed_at' => $isSigned ? $item->signed_at->toIso8601String() : null,
                ];
            })->values(),
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    /**
     * @return list<array{work_date: string, daily_rate: int, late_minutes: int, late_deduction: int, net_pay: int}>
     */
    private function dailyBreakdown(PayrollItem $item): array
    {
        $latenessByDate = $item->latenessDetails->keyBy(
            fn (PayrollLatenessDetail $detail): string => $detail->work_date->toDateString(),
        );
        $snapshot = $item->attendance_snapshot ?? [];
        $dailyDetails = $snapshot['daily_details'] ?? collect($snapshot['work_dates'] ?? [])
            ->map(fn (string $workDate): array => [
                'work_date' => $workDate,
                'daily_rate' => $item->daily_rate,
                'late_minutes' => 0,
            ])
            ->all();

        return collect($dailyDetails)->map(function (array $detail) use ($latenessByDate): array {
            $workDate = (string) $detail['work_date'];
            $dailyRate = (int) ($detail['daily_rate'] ?? 0);
            $lateness = $latenessByDate->get($workDate);
            $lateMinutes = (int) ($lateness->late_minutes ?? $detail['late_minutes'] ?? 0);
            $lateDeduction = (int) ($lateness->deduction_amount ?? 0);

            return [
                'work_date' => $workDate,
                'daily_rate' => $dailyRate,
                'late_minutes' => $lateMinutes,
                'late_deduction' => $lateDeduction,
                'net_pay' => max(0, $dailyRate - $lateDeduction),
            ];
        })->values()->all();
    }

    public function sign(Request $request, int $itemId): JsonResponse
    {
        $validated = $request->validate([
            'signature' => ['required', 'image', 'mimes:png', 'max:512', 'dimensions:min_width=100,min_height=40'],
            'acknowledged' => ['required', 'accepted'],
        ]);
        $signature = $validated['signature'];
        $signaturePath = null;
        $wasAlreadySigned = false;

        try {
            $item = DB::transaction(function () use ($request, $itemId, $signature, &$signaturePath, &$wasAlreadySigned): PayrollItem {
                $item = PayrollItem::query()
                    ->whereKey($itemId)
                    ->whereIn('id', $this->availableSlipsQuery((int) $request->user()->id)->select('id'))
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($item->signed_at !== null && $item->signature_path !== null) {
                    $wasAlreadySigned = true;

                    return $item;
                }

                $signatureContents = $signature->getContent();
                $signaturePath = 'payroll-signatures/'.$item->user_id.'/'.Str::uuid().'.png';
                if (! Storage::disk('local')->put($signaturePath, $signatureContents)) {
                    throw new RuntimeException('Tanda tangan gagal disimpan.');
                }

                $item->forceFill([
                    'signature_path' => $signaturePath,
                    'signed_at' => now(),
                    'signature_sha256' => hash('sha256', $signatureContents),
                    'signature_acknowledgment' => 'Saya menyatakan tanda tangan ini digunakan sebagai bukti persetujuan untuk membuka slip gaji periode ini.',
                ])->save();

                return $item;
            });
        } catch (Throwable $exception) {
            if ($signaturePath !== null) {
                Storage::disk('local')->delete($signaturePath);
            }

            throw $exception;
        }

        return response()->json([
            'success' => true,
            'message' => $wasAlreadySigned ? 'Slip gaji sudah ditandatangani.' : 'Tanda tangan berhasil disimpan.',
            'data' => [
                'signed_at' => $item->signed_at->toIso8601String(),
            ],
        ]);
    }

    public function download(Request $request, int $itemId): Response
    {
        $item = $this->availableSlipsQuery((int) $request->user()->id)
            ->whereKey($itemId)
            ->with(['period.approver', 'period.payer', 'latenessDetails'])
            ->firstOrFail();
        abort_unless($item->signed_at !== null && $item->signature_path !== null, 403, 'Tanda tangani slip gaji sebelum mengunduhnya.');
        $period = $item->period;

        ActivityLog::log('employee.payroll_slip_downloaded', "Payroll item ID: {$item->id}", [
            'payroll_period_id' => $period->id,
            'slip_number' => $item->slip_number,
        ]);

        return Pdf::loadView('admin.payroll.slip', compact('period', 'item'))
            ->setPaper('a4', 'portrait')
            ->download($item->slip_number.'.pdf');
    }
}
