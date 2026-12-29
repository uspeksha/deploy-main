# Verifikasi wajah untuk absensi

## Alur dan data

- Karyawan membuka pendaftaran melalui akses cepat **Verifikasi wajah** di Beranda; tautan yang sama juga tersedia dari halaman Absensi Masuk dan Absensi Pulang. Aplikasi meminta persetujuan eksplisit sebelum kamera dibuka dan sebelum selfie dikirim.
- Server Sistem Absensi mengekstrak embedding dari selfie. Selfie pendaftaran dan embedding sementara disimpan terenkripsi menggunakan `APP_KEY` sampai HR menyetujui atau menolak.
- HRD meninjau selfie pada halaman **Verifikasi Wajah**. Setelah keputusan, selfie dihapus. Penolakan juga menghapus embedding.
- Pendaftaran yang tidak ditinjau selama 7 hari kedaluwarsa dan menghapus selfie serta embedding. Pekerjaan pembersihan dijalankan lewat Laravel Scheduler; API status dan halaman HR juga membersihkan data kedaluwarsa.
- Setelah persetujuan, hanya embedding terenkripsi yang disimpan. Karyawan dapat mencabut persetujuan di aplikasi; embedding dihapus dan absensi berikutnya perlu ditangani HR.
- Foto yang dikirim sebagai bukti absensi mengikuti penyimpanan absensi yang sudah ada dan tidak dihapus oleh fitur pendaftaran ini.
- Penolakan atau gangguan verifikasi hanya menampilkan instruksi untuk menghubungi HR; fitur ini belum membuat tiket atau antrean pengecualian absensi manual.

## Model dan lisensi

Ekstraksi berjalan lokal di container Sistem Absensi, tanpa API biometrik pihak ketiga. Model YuNet dan SFace berasal dari OpenCV Zoo pada commit `48b10fa505aeb51fbd127fc60a5c660040e823b7`; build memverifikasi SHA-256 file model dan menyertakan lisensi MIT YuNet serta Apache-2.0 SFace.

Ambang cosine default `0.363` adalah nilai contoh dari implementasi SFace OpenCV, bukan kalibrasi khusus karyawan atau perangkat organisasi ini. Sebelum mewajibkan pendaftaran untuk semua akun, evaluasi false accept/false reject pada kondisi kamera dan pencahayaan nyata serta sediakan prosedur banding manual HR.

## Rollout

- Akun yang telah didaftarkan dan disetujui HR langsung menjalani pencocokan server pada absen masuk/pulang reguler dan endpoint absen lembur yang mengirim foto selfie.
- `submit-lembur` tetap memakai foto bukti pekerjaan dan bukan foto selfie; endpoint pengajuan bukti ini tidak menjalani pencocokan wajah.
- `FACE_VERIFICATION_ENFORCED` default `false`. Mengaktifkannya membuat akun tanpa pendaftaran yang disetujui ditolak dari absensi reguler dan diarahkan ke pemeriksaan manual HR. Aktifkan hanya setelah persetujuan dan kesiapan jalur manual untuk seluruh karyawan.
- Pemeriksaan ini mencocokkan kemiripan wajah, bukan liveness. Foto/video yang ditampilkan ke kamera belum tentu dapat dicegah.
- Simpan `APP_KEY` dengan aman dan jangan menggantinya tanpa rencana migrasi; data biometrik terenkripsi memakai kunci aplikasi tersebut.
