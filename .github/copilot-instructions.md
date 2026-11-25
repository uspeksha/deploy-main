# Aturan Perubahan dan Rilis Sistem Absensi

- Untuk perubahan web atau aplikasi yang diminta pengguna, tuntaskan implementasi, jalankan tes yang relevan, lalu upayakan rilis ke production dalam pekerjaan yang sama. Jangan menyebut perubahan sudah live sebelum memverifikasinya.
- Sebelum deploy, pastikan targetnya hanya layanan Sistem Absensi. Periksa kondisi production dan siapkan cara rollback; jangan mengubah aplikasi lain, menghapus data/volume, atau menjalankan pembersihan Docker yang luas.
- Setelah deploy web, periksa status layanan dan endpoint penting. Jika tes, akses, kredensial, atau kondisi rollback menghalangi rilis aman, jangan memaksakan deploy; jelaskan perubahan yang sudah dilakukan dan kendala spesifiknya.
- Untuk perubahan aplikasi karyawan, jalankan validasi dan buat APK release yang ditandatangani dengan kunci rilis yang sama. Naikkan versi/build, publikasikan APK beserta manifest update melalui mekanisme updater aplikasi, dan verifikasi keduanya tersedia sebelum menyatakan karyawan dapat menekan **Update**.
- Rilis aplikasi yang membutuhkan perubahan backend harus mengurutkan dan memverifikasi deploy backend serta kompatibilitas aplikasi. Jangan mengunggah manifest atau menawarkan update sebelum APK valid siap dipasang.
- Jangan pernah meminta atau menampilkan password, keystore, token, maupun secret. Jika signing, autentikasi, atau izin publikasi tidak tersedia, hentikan langkah tersebut dan sebutkan blocker tanpa mengklaim rilis selesai.
- Beri laporan akhir singkat dalam Bahasa Indonesia: perubahan, status tes, status web/aplikasi live, dan tindakan yang masih menunggu pengguna.
