 Absensi Backend & Admin Panel 

Backend service dan web admin untuk **Aplikasi Absensi (Flutter)**.  
Aplikasi Flutter digunakan oleh **user**, sementara project ini handle **API + Web Admin**.

Siap dipakai buat production, scalable, dan gampang diintegrasi.

 Tech Stack

-  Backend: Laravel
-  Client App: Flutter (consume REST API)
-  Database: MySQL / PostgreSQL
-  Authentication: Sanctum (API Token)
-  Web Admin: Blade + Tailwind / Bootstrap

## Kolaborasi dan Validasi

Jangan commit langsung ke `develop`. Buat branch untuk setiap pekerjaan, lalu ajukan pull request agar perubahan bisa ditinjau sebelum digabung:

```bash
git pull --ff-only origin develop
git switch -c feature/nama-perubahan
# kerjakan dan uji perubahan
git add .
git commit -m "Jelaskan perubahan"
git push -u origin feature/nama-perubahan
```

GitHub Actions menjalankan `npm run build`, `composer test`, `composer format:check`, `composer analyse`, pemeriksaan cache production Laravel, dan build Docker pada pull request menuju `develop`. Di pengaturan repository, aktifkan branch protection untuk `develop`: wajibkan pull request, minimal satu persetujuan, dan status check `validate`; larang force-push dan penghapusan branch. Tanpa branch protection, anggota tim masih bisa melewati pemeriksaan dengan push langsung.

Sebelum meminta review, jalankan `npm ci`, `composer install`, `npm run build`, `composer test`, `composer format:check`, dan `composer analyse` secara lokal. Jangan commit `.env`, `public/hot`, atau perubahan build yang tidak disengaja. Setiap pull request yang memang mengubah tampilan atau perilaku harus menjelaskan perubahan yang diharapkan dan menyertakan tangkapan layar sebelum/sesudah untuk halaman UI terkait. Build dan tes otomatis menangkap banyak regresi, tetapi tidak dapat menjamin semua perubahan visual atau perilaku tetap sama.

## Statistik Dashboard Absensi

Dashboard admin menampilkan jumlah karyawan aktif laki-laki, perempuan, dan yang jenis kelaminnya belum diisi. HRD dapat mengisi data tersebut saat membuat atau mengedit akun karyawan. Ranking bulanan menampilkan maksimal tiga karyawan untuk kategori hadir, sakit, terlambat, dan izin, dihitung dari catatan absensi yang disetujui. Jika jumlahnya seri, urutan nama lalu ID karyawan menjadi pemutus seri yang konsisten.

## Impor Massal Karyawan

HRD dapat mengunduh template CSV dari bagian **Data Karyawan**, mengisi satu baris per karyawan, lalu mengunggah file `.xlsx` atau `.csv` (maksimal 500 baris dan 10 MB). Impor menampilkan pratinjau dan validasi sebelum akun dibuat; bila ada baris bermasalah, seluruh batch harus diperbaiki dan diunggah kembali. Email dan Employee ID yang sudah terdaftar atau duplikat dalam file ditolak.

Kolom wajib: `Employee ID`, `Full Name`, `Email`, `Mobile Phone`, `Residential Address`, `Department`, `Employment Type`, `Join Date`, `Work Location`, `NIK`, `Bank Name`, `Bank Account`, `Bank Account Holder`, dan `Daily Rate`. Tarif harus berupa angka bulat tanpa simbol mata uang. Jenis karyawan yang diterima adalah `organik` atau `freelance`, lokasi `office` atau `produksi`, dan bank `BCA` atau `BRI`. Kolom `Organization` dapat digunakan sebagai departemen, tetapi HRD harus mengonfirmasi pemetaan tersebut saat pratinjau.

Pastikan NIK memang NIK 16 digit (bukan NPWP) dan simpan Employee ID, nomor telepon, NIK, serta nomor rekening sebagai teks di Excel agar angka nol atau digit tidak hilang. Data pratinjau disimpan sementara dalam cache terenkripsi selama maksimal satu jam. Akun dibuat nonaktif lebih dulu; hanya akun yang email akses sementaranya berhasil dikirim yang diaktifkan. Jika pengiriman gagal, HRD dapat mengirim ulang akses dari daftar karyawan.

## Payroll Mingguan dan Bulanan

Payroll is available to HRD accounts from the **Penggajian Karyawan** sidebar menu. It uses approved, non-mocked `hadir` attendance records and counts at most one approved check-in per employee per local work date. Absences and unapproved records are not paid.

- Payroll **Mingguan** applies to freelance employees. Its existing periods are Minggu 1 (the 1st–15th) and Minggu 2 (the 16th through the actual last day of the selected month).
- Payroll **Bulanan** applies only to approved organik employees and covers the 1st through the actual last day of the selected month. Each approved attendance date must have an effective daily rate for that employee before HRD can generate the period.
- Each employee has an individually configured daily rate in Data Karyawan; Rp120.000 is only the legacy/default rate, not a universal monthly salary. Gross pay is that employee's effective daily rate for each approved attendance date in the period.
- A full 30 minutes of stored lateness per work date deducts Rp7.500; other deductions are not added automatically.
- HRD records each employee's daily rate and effective date; rate history is retained.
- The current attendance system stores lateness against its fixed 08:00 baseline. Payroll snapshots this stored value and labels the baseline; it does not recalculate or change attendance records.
- Each period can be generated only once as a snapshot. Drafts move through **Draft → Menunggu Persetujuan → Disetujui → Dibayarkan**. “Dibayarkan” is a manual confirmation with a required reference, not a bank transfer.
- Unpaid freelance payroll displays, exports, and slips recalculate from the latest effective daily rate; monthly payroll uses the rate effective on each approved attendance date. Paid payroll retains its original snapshot.
- When HRD confirms a period as paid, each employee linked to a payroll slip receives an in-app inbox notification. Opening it goes to the employee's own payslip list; unpaid periods and other employees' slips are not exposed by the notification.
- Unpaid periods can be cancelled with a reason and recreated as a new draft for the same period using the **Buat Payroll Baru** action. The cancelled payroll remains in history, and the recreation is recorded automatically. Paid snapshots remain locked; any post-payment difference must be entered and settled through the manual reconciliation log and does not change the original slip or trigger a payment.
- HRD can review details, export the period to Excel, preview/print a slip, and download its PDF. The Excel export includes bank, account number, and account-holder name from the employee profile; handle the file as confidential financial data. Employees cannot access another person’s slip through this admin feature.

## Production Deployment

The checked-in `.env.example` is for local development. Do not copy its values unchanged to production: it enables debug mode and defaults to SQLite. Configure the production environment outside source control with at least:

- `APP_ENV=production`, `APP_DEBUG=false`, the canonical HTTPS `APP_URL`, and a strong `APP_KEY`. Generate the key once for a new installation and preserve it across releases; changing it can invalidate sessions and data encrypted by Laravel.
- A production database connection and credentials. This application supports MySQL and PostgreSQL; install the matching PHP PDO driver. Do not point production at the development SQLite database.
- Working mail credentials and a sender address on a domain authorized by the mail provider. Employee account activation and password-reset flows depend on mail delivery.
- `SESSION_SECURE_COOKIE=true` when the public site uses HTTPS. Keep the session and cache stores backed by services that are available and migrated in production.
- For the production hostname, point `sistemabsensi.followme.id` to the server, route it to this app through the reverse proxy, provision HTTPS, and set `APP_URL=https://sistemabsensi.followme.id`. Keep the previous `app.followme.id` hostname serving or proxying the API and APK update paths until existing mobile installations have updated.
- Configure the private S3 backup destination with a bucket-scoped access key, correct region, and endpoint/path-style settings when using an S3-compatible provider. For Cloudflare R2, use `AWS_DEFAULT_REGION=auto` and `AWS_ENDPOINT=https://<ACCOUNT_ID>.r2.cloudflarestorage.com`; keep the bucket private and use R2 S3 API credentials scoped to that bucket. Set a unique `BACKUP_ARCHIVE_PASSWORD` outside source control and keep a separate copy in a password manager; losing it makes encrypted backups unrecoverable. The backup archive must not be stored only inside the application container or on the same server. Backup emails are status notifications, not archive attachments; they identify the result, time, archive filename, and configured storage location. Their recipient is `MAIL_FROM_ADDRESS`, as configured in [config/backup.php](./config/backup.php).

Use PHP 8.2 or newer and install the PHP extensions required by `composer.json` and the selected database driver. The PHP runtime serving requests (PHP-FPM/Apache) must have the same required extensions as the CLI used for Artisan commands.

### Release checklist

1. Run the existing CI workflow for the release: it installs Composer and npm dependencies, builds production assets, and runs `composer test`. Do not deploy a release with a failing `validate` check.
2. Install production PHP dependencies and build or publish the frontend assets:

   ```bash
   composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
   npm ci
   npm run build
   ```

   If Node.js is not installed on the application server, build `public/build` in CI and include that directory in the release artifact.
3. Configure and verify the production environment and database target before running any migration. Back up the intended database and check its current migration state:

   ```bash
   php artisan migrate:status
   php artisan migrate --force
   ```

   Run these commands only against the intended production database. Never use `migrate:fresh` or run seeders as a deployment shortcut. The payroll schema is added by `database/migrations/2026_10_23_000000_create_payroll_tables.php`; review pending migrations and their impact before applying them.
4. Ensure `storage/` and `bootstrap/cache/` are writable by the PHP-FPM/web-server account without making them world-writable. Run `php artisan storage:link` if the app serves files from the public disk.
5. After configuring the S3 destination and archive encryption password, run a backup explicitly to S3 and confirm it is listed as healthy and visible in the private bucket. Test restoring it into an isolated non-production database/environment before relying on it. Do not test restoration over the live database.
6. After setting environment values and applying migrations, build Laravel's production caches and verify that the release responds successfully at `/up`:

   ```bash
   php artisan optimize
   ```

   If queue workers or scheduled tasks are enabled in the deployment, restart the workers after release and configure the scheduler separately.

### Docker deployment

The repository includes a multi-stage Dockerfile. Build it from the repository root and provide production configuration at runtime; never bake `.env` or credentials into the image:

```bash
docker build -t deploy-main:release .
docker run --detach --name deploy-main \
  --publish 8080:80 \
  --env-file /path/to/production.env \
  --restart unless-stopped \
  deploy-main:release
```

The runtime environment file must set the production values listed above, including a database host reachable from the container. `storage/` is writable by the application user; mount persistent storage if users upload files that must survive container replacement. Run database backup and migrations as a release step against the intended database before switching traffic to the new container. The image serves Laravel's `/up` health endpoint through Apache.

For reverse-proxy deployments, set `TRUSTED_PROXIES` to the proxy IP addresses or CIDRs (comma-separated). Do not use `*`; configure the edge proxy to overwrite forwarded headers and block direct public access to the application origin. Keep `APP_URL` set to the canonical public HTTPS URL; password-reset links use this configured host rather than request headers.

Take and verify backups before schema changes. Rolling back application code does not automatically roll back database migrations; have a tested recovery plan before applying a migration to production.

### Local Docker Compose

For local Docker testing, `compose.yaml` runs the application and MariaDB on a private Compose network. MariaDB is published only on localhost at `127.0.0.1:3307`, and its data is stored in the `mariadb_data` volume. The app is available at `http://127.0.0.1:8081`; this local setup is not a production hosting recommendation.

The Compose project name, private network, and persistent volumes are explicitly fixed to `deploy-main` and the existing resource names. Always target this project explicitly for operations:

```bash
docker compose --project-name deploy-main -f compose.yaml ps
docker compose --project-name deploy-main -f compose.yaml up -d app
```

Before any destructive operation, confirm the listed project and services. Never use `down -v` or a broad Docker cleanup command; other applications on the same Docker host belong to separate projects and must not be touched.

The Compose app service reads the existing `.env` but overrides `DB_HOST=db` and `DB_PORT=3306`. MariaDB is published on `127.0.0.1:3307` for host-run `php artisan serve`; set `DB_HOST=127.0.0.1` and `DB_PORT=3307` in the local `.env`. This avoids conflicting with a host MySQL server on port 3306. Create the database root-password file before starting Compose:

```bash
cp docker/mariadb.env.example docker/mariadb.env
```

Replace the example root password in `docker/mariadb.env` with a unique random value. Set `DB_CONNECTION=mysql`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` in the ignored local `.env`. Never commit either file or share its contents.

To preserve an existing local database, make a backup first and import it into the new Compose database before starting the application. These commands create a dump outside the repository and do not modify the source database:

```bash
mariadb-dump --single-transaction -u YOUR_DB_USERNAME -p followme > /tmp/followme-backup.sql
docker compose up -d db
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"' < /tmp/followme-backup.sql
```

Replace `YOUR_DB_USERNAME` with the local database username; `-p` prompts for its password. The import uses the Compose app database credentials from `.env`. Keep the backup private and delete it securely when it is no longer needed. Check that the imported database is the intended one before running any migration.

Then inspect migration status and apply only the migrations required by the release:

```bash
docker compose run --rm app php artisan migrate:status
docker compose run --rm app php artisan migrate --force
docker compose up -d app
```

Do not run `docker compose down -v` if you need to preserve the Compose database volume.

 Arsitektur Singkat
