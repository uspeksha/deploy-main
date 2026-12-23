<x-app-layout>
    <x-slot name="header">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-white">Verifikasi Wajah</h1>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Periksa pendaftaran biometrik karyawan sebelum fitur dipakai untuk mencocokkan absensi.</p>
        </div>
    </x-slot>

    <div class="ui-page hrd-workspace space-y-6">
        @if (session('success'))
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200" role="status">
                {{ session('success') }}
            </div>
        @endif
        @if ($errors->any())
            <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-200" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <div class="ui-panel p-4 text-sm text-slate-700 dark:text-slate-200">
            Foto pendaftaran disimpan terenkripsi di database hanya untuk pemeriksaan HR. Foto dihapus setelah keputusan atau otomatis setelah 7 hari. Template wajah tersimpan terenkripsi; karyawan dapat mencabut persetujuannya dari aplikasi.
        </div>

        <div class="space-y-4">
            @forelse ($enrollments as $enrollment)
                <article class="ui-panel grid gap-5 p-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div class="space-y-3">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-900 dark:text-white">{{ $enrollment->user?->name ?? 'Karyawan tidak tersedia' }}</h2>
                            <p class="text-sm text-slate-500 dark:text-slate-400">
                                {{ $enrollment->user?->id_karyawan ?? '-' }} · {{ $enrollment->user?->departemen ?? '-' }}
                            </p>
                            <p class="text-sm text-slate-500 dark:text-slate-400">{{ $enrollment->user?->email ?? '-' }}</p>
                        </div>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Persetujuan: {{ $enrollment->consented_at?->format('d M Y H:i') ?? '-' }} · Dikirim: {{ $enrollment->submitted_at?->format('d M Y H:i') ?? '-' }}
                        </p>
                        <form method="POST" action="{{ route('admin.face-enrollments.decision', $enrollment) }}" class="space-y-3">
                            @csrf
                            <label class="block text-sm font-medium text-slate-700 dark:text-slate-200" for="review_notes_{{ $enrollment->id }}">Catatan penolakan (wajib jika ditolak)</label>
                            <textarea id="review_notes_{{ $enrollment->id }}" name="review_notes" maxlength="500" rows="2" class="ui-input w-full"></textarea>
                            <div class="flex flex-wrap gap-2">
                                <button class="ui-button-primary min-h-10 px-4" type="submit" name="decision" value="approved">Setujui</button>
                                <button class="ui-button-secondary min-h-10 px-4 text-rose-700" type="submit" name="decision" value="rejected" onclick="return confirm('Tolak pendaftaran ini dan hapus foto serta template wajah?')">Tolak &amp; hapus</button>
                            </div>
                        </form>
                    </div>
                    <div>
                        <img
                            src="{{ route('admin.face-enrollments.photo', $enrollment) }}"
                            alt="Foto pendaftaran wajah {{ $enrollment->user?->name ?? 'karyawan' }}"
                            class="max-h-80 w-full rounded-xl border border-slate-200 object-contain dark:border-slate-700"
                            referrerpolicy="no-referrer"
                        >
                    </div>
                </article>
            @empty
                <div class="ui-panel p-8 text-center text-sm text-slate-500 dark:text-slate-400">
                    Tidak ada pendaftaran wajah yang menunggu pemeriksaan.
                </div>
            @endforelse
        </div>

        {{ $enrollments->links() }}
    </div>
</x-app-layout>
