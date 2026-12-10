# Persetujuan membuka slip gaji

Karyawan menandatangani slip yang telah dibayar melalui aplikasi sebelum
membukanya. Aplikasi mengirim gambar PNG dan persetujuan pembukaan ke API.
Server menyimpan berkas di disk privat Laravel
(`storage/app/private/payroll-signatures`) dan mencatat waktu, hash SHA-256,
serta teks persetujuan pada item payroll.

API hanya menerima tanda tangan untuk slip milik karyawan yang sedang login
dan sudah berstatus dibayar. Unduhan PDF ditolak sebelum tanda tangan tersimpan.
Halaman payroll admin menampilkan status tanda tangan dan waktu persetujuan.

Tanda tangan ini adalah bukti persetujuan pembukaan internal aplikasi;
implementasi ini tidak menyatakan bahwa tanda tangan tersebut merupakan
tanda tangan elektronik tersertifikasi.

Setelah deploy, jalankan migrasi database sebelum aplikasi melayani permintaan
penandatanganan. Pastikan direktori `storage/app/private/payroll-signatures`
dapat ditulis oleh proses aplikasi dan termasuk dalam kebijakan backup privat.
Layanan app harus memasang direktori tersebut pada storage persisten;
`compose.yaml` mengatur volume `deploy-main_payroll_signature_storage`.
Workflow deploy production menolak penggantian app bila mount itu tidak ada
atau read-only.

Rollback aplikasi dapat mengembalikan image lama tanpa menghapus kolom baru
yang nullable. Pertahankan migrasi dan file tanda tangan privat; rollback
skema akan menghapus catatan bukti tanda tangan.
