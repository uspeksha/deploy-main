# Persetujuan HRD di aplikasi karyawan

Fitur persetujuan ini menambahkan layar HRD di aplikasi Flutter dan endpoint API baru. Halaman web serta endpoint absensi lama tetap dipakai seperti sebelumnya. Pengajuan izin, sakit, cuti, dan lembur tetap menggunakan data dan proses bisnis yang sudah ada; koreksi jam absensi menggunakan tabel `attendance_corrections`.

## Alur aplikasi

- Akun HRD tetap menggunakan beranda dan fitur absensi karyawan; menu Persetujuan HRD hanya tersedia untuk role HRD/admin.
- Antrean memakai API dan status yang sama dengan web, dengan filter status, jenis pengajuan, nama karyawan, dan rentang tanggal.
- Detail menampilkan identitas pemohon, rentang/tanggal dan jam absensi yang relevan, alasan, status, serta riwayat tindakan.
- HRD dapat memproses pengajuan satu per satu atau menyetujui pilihan secara massal setelah konfirmasi. Hasil massal mengikuti keberhasilan tiap item, bukan menganggap semua berhasil.
- HRD tidak dapat memproses pengajuannya sendiri; aturan ini tetap ditegakkan backend.

## Konfigurasi dan akun HRD

Fitur API dapat dimatikan dengan `HR_MOBILE_APPROVALS_ENABLED=false`. Nilai default-nya aktif.

Role aplikasi berbeda dari departemen. Di web, HRD yang berwenang dapat membuka **Data Karyawan → Edit Data Karyawan → Akses aplikasi**, lalu memilih role **HRD — absen dan persetujuan**. Akun harus aktif dan sudah disetujui; perubahan role mengakhiri sesi web/API akun tersebut sehingga pengguna harus login kembali. Perubahan departemen saja tidak memberikan akses HRD.

Seeder akun HRD yang sudah tersedia hanya membuat akun bila email belum terpakai:

```sh
php artisan db:seed --class=AdminUserSeeder
```

Sediakan `HRD_ADMIN_EMAIL` dan `HRD_ADMIN_PASSWORD` melalui konfigurasi rahasia environment sebelum menjalankan seeder. Seeder tidak menimpa akun yang sudah ada. Jangan memasukkan kredensial ke repository atau membagikannya melalui log.

## Migrasi dan rollback

Periksa status migrasi dan target database terlebih dahulu. Terapkan hanya migrasi fitur ini setelah memastikan schema dasar tersedia:

```sh
php artisan migrate --path=database/migrations/2026_12_09_100000_add_mobile_hrd_approval_metadata.php --force
```

Migrasi hanya menambah kolom nullable beserta indeks dan foreign key; tidak mengubah atau menghapus data lama. Untuk rollback:

```sh
php artisan migrate:rollback --path=database/migrations/2026_12_09_100000_add_mobile_hrd_approval_metadata.php --force
```

Rollback menghapus metadata baru, tetapi tidak menghapus baris pengajuan atau absensi lama. Sebelum menjalankan migrasi di production, tinjau seluruh migrasi lain yang masih pending agar tidak ikut diterapkan tanpa persetujuan.

## Validasi

```sh
php artisan test tests/Feature/Api/HrdApprovalApiTest.php
php artisan test tests/Feature/Admin/EmployeeManagementTest.php
php artisan test
cd followme && flutter test
```

## Checklist manual sebelum rilis

- Login sebagai karyawan lama, HRD, dan admin; pastikan role lama tidak berubah.
- Periksa clock in/out dan riwayat pribadi untuk tiap role.
- Ajukan izin, sakit, cuti, dan lembur melalui alur yang sudah ada.
- Ajukan koreksi absensi dari dashboard aplikasi dengan jam masuk/keluar dan alasan yang valid.
- Pastikan karyawan biasa ditolak ketika membuka endpoint persetujuan HRD.
- Pastikan HRD dapat melihat antrean, filter, detail, histori, dan penghitung pending.
- Approve pengajuan satuan dan bulk; pastikan cuti memakai saldo serta aturan bisnis lama.
- Reject tanpa catatan harus ditolak; reject dengan catatan harus tersimpan.
- Pastikan HRD tidak bisa memproses pengajuannya sendiri; admin atau HRD lain dapat meninjau pengajuan HRD.
- Setujui koreksi, lalu pastikan jam absensi berubah dan nilai lama tetap ada di audit log.
- Pastikan pengajuan yang sudah diproses tidak dapat diproses ulang; cek notifikasi pemohon dan HRD.
- Matikan feature flag di environment non-production dan pastikan endpoint baru tidak tersedia.

Rilis aplikasi harus menggunakan signing key yang sama. Deploy dan verifikasi backend terlebih dahulu; jangan publikasikan manifest updater sebelum APK bertanda tangan yang cocok dengan nomor versi dan build sudah tersedia.
