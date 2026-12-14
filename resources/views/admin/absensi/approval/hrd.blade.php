<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                @if (request('section') === 'employees')
                    <h2 class="text-2xl font-bold leading-tight text-gray-900 dark:text-white">Data Karyawan</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Kelola akun, detail, dan status karyawan.</p>
                @else
                    <h2 class="text-2xl font-bold leading-tight text-gray-900 dark:text-white">Approval HRD</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Tinjau dan setujui izin, cuti, serta pengajuan absensi lainnya.</p>
                @endif
            </div>
        </div>
    </x-slot>

    <div class="ui-page hrd-workspace" x-data="{ section: @js(request('section') === 'employees' || ($errors->any() && ! $errors->has('catatan_admin')) ? 'employees' : 'approvals') }">
        @foreach (['success', 'warning', 'error'] as $flashType)
            @if (session($flashType))
                <div class="rounded-xl border px-4 py-3 text-sm {{ [
                    'success' => 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200',
                    'warning' => 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200',
                    'error' => 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-200',
                ][$flashType] }}">
                    {{ session($flashType) }}
                </div>
            @endif
        @endforeach

        <div class="ui-tabs w-fit" role="tablist" aria-label="Bagian HRD">
            <button type="button" role="tab" id="hrd-tab-approvals" aria-controls="hrd-panel-approvals"
                    :aria-selected="section === 'approvals'" :class="{ 'active': section === 'approvals' }" @click="section = 'approvals'"
                    class="ui-tab gap-2">
                <i class="fas fa-clipboard-check"></i> Approval
            </button>
            <button type="button" role="tab" id="hrd-tab-employees" aria-controls="hrd-panel-employees"
                    :aria-selected="section === 'employees'" :class="{ 'active': section === 'employees' }" @click="section = 'employees'"
                    class="ui-tab gap-2">
                <i class="fas fa-users"></i> Data Karyawan
            </button>
        </div>

        <section id="hrd-panel-employees" x-show="section === 'employees'" x-cloak role="tabpanel"
                 aria-labelledby="hrd-tab-employees">
            @include('admin.absensi.approval.partials.employee-management')
        </section>

        <section id="hrd-panel-approvals" x-show="section === 'approvals'" x-cloak role="tabpanel"
                 aria-labelledby="hrd-tab-approvals" class="space-y-5">
            <div class="hrd-filter-bar">
                <div>
                    <p class="hrd-filter-label">Status</p>
                    <nav class="ui-tabs" aria-label="Status pengajuan">
                        @foreach (['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'] as $filter => $label)
                            <a href="{{ request()->fullUrlWithQuery(['section' => 'approvals', 'status' => $filter]) }}"
                               @class(['ui-tab', 'active' => $status === $filter])
                               @if ($status === $filter) aria-current="page" @endif>
                                {{ $label }}
                            </a>
                        @endforeach
                    </nav>
                </div>
                <div>
                    <p class="hrd-filter-label">Jenis pengajuan</p>
                    <nav class="ui-tabs" aria-label="Jenis pengajuan">
                        @foreach (['all' => 'Semua', 'izin' => 'Izin', 'cuti' => 'Cuti'] as $filter => $label)
                            <a href="{{ request()->fullUrlWithQuery(['section' => 'approvals', 'request_category' => $filter]) }}"
                               @class(['ui-tab', 'active' => $category === $filter])
                               @if ($category === $filter) aria-current="page" @endif>
                                {{ $label }}
                            </a>
                        @endforeach
                    </nav>
                </div>
            </div>

            <section class="space-y-4">
                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">
                    Pengajuan {{ $category === 'all' ? 'absensi' : $category }}
                    <span class="ml-1 font-normal text-gray-500">({{ $submissions->count() }})</span>
                </h3>
                @include('admin.absensi.approval.table', ['submissions' => $submissions])
            </section>

        </section>
    </div>

    @include('admin.absensi.approval.partials.reject-modal')
    @include('admin.absensi.approval.partials.image-preview-modal')
</x-app-layout>
