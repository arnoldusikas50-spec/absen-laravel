# Catatan Perubahan

Semua perubahan penting aplikasi Absen (Ikasmedia) dicatat di berkas ini.
Format mengikuti [Keep a Changelog](https://keepachangelog.com/id/1.1.0/),
dan penomoran versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [2.4.0] - 2026-12-10

Rilis pemantapan kualitas kode: analisis statis PHPStan level 9 (maksimum)
untuk **seluruh `app/`**, perbaikan sejumlah bug laten yang ditemukan
analisis statis, pemasangan foreign key presensi, dan pembersihan data
yatim. Tidak ada perubahan fitur untuk pengguna akhir selain perbaikan
perilaku di bawah.

### Ditambahkan

- Command `presensi:prune-orphans` — laporan dry-run dan pembersihan
  referensi yatim `presensi_siswa.id_kelas` / `lokasi_id` (lokasi di-NULL-kan;
  baris kelas yatim hanya dihapus dengan flag eksplisit
  `--delete-orphan-kelas`).
- Helper konversi nilai campuran `strVal()` / `intVal()` / `floatVal()` di
  BaseController untuk nilai dari request, JSON, dan baris database.
- Pencarian binary `mysqldump` untuk Windows (Laragon/XAMPP) pada
  `db:backup`, yang sebelumnya hanya memeriksa path Linux dan `command -v`.
- Direktori `storage/backups/` kini masuk `.gitignore` agar dump database
  tidak pernah ikut ter-commit.

### Diubah

- PHPStan dinaikkan bertahap level 6 → 7 → 8 → 9 dan scope-nya diperluas
  dari Controllers/Models/Services/Jobs ke **seluruh `app/`** (Libraries,
  Support, Console, Middleware, Requests, Providers). Gate CI menjadi satu
  langkah level 9 tanpa baseline maupun `@phpstan-ignore` baru.
- `AuthModel::user()` kini mengembalikan `?User` terpadu (sebelumnya
  campuran User/AuthModel), dengan `@property` lengkap di model User dan
  AuthModel sesuai skema tabel.
- `BaseController::$db` bertipe `Connection` non-nullable dan selalu
  diisi di konstruktor; deklarasi ulang properti di controller turunan
  dihapus.
- `AttendancePolicy::setting()` bertipe `?\stdClass`; parameter
  `$setting` pada layanan penalti/jadwal menjadi `?object` (null aman
  karena semua pembacaan memakai `??`).
- Merge setting surat (Surat/Teguran) kini dibangun sebagai `stdClass`
  dari atribut model, bukan clone model Eloquent.
- Cache service worker dinaikkan ke `presensi-v14`.
- Nomor versi tampilan (login, layout utama, login guru mobile) kini
  v2.4.0.

### Diperbaiki

- Halaman OSIS me-render view `auth/login-1` yang tidak ada (500 saat
  belum login); diganti redirect ke halaman login seperti controller lain.
- CronJob: pemanggilan `statusCode()` pada objek Response hasil `body()`
  yang sebenarnya akan fatal saat ada kegagalan cron — kini status 500
  dipasang pada builder sebelum body dibuat.
- RouterosAPI: pembaca respons MikroTik kini mengurai baris atribut
  (`!re`, `=key=value`) menjadi asosiatif (sebelumnya dibuang), dan cek
  login `!done` yang selalu false diperbaiki.
- `TteQr`: cabang `QrCode::create()` yang sudah tidak ada di versi
  endroid/qr-code terpasang dihapus beserta ignore lamanya.
- Foreign key presensi akhirnya terpasang semua (5 FK): ditemukan
  signedness `presensi_siswa.id_kelas` yang tidak cocok dengan PK
  `master_kelas.id_kelas` (INT signed dari dump), diperbaiki lewat
  migration koreksi; satu baris `absensi_harian` zero-date (`tgl =
  '0000-00-00'`, duplikat gagal-simpan dari baris sah di hari yang sama)
  dihapus karena membuat semua ALTER pada tabel gagal di strict mode.
- Data yatim dibersihkan di database produksi: 22 `lokasi_id` di-NULL-kan
  dan 27 baris `id_kelas` yatim (presensi 2026-09-11 dari kelas yang sudah
  dihapus) dihapus — didahului backup penuh (`storage/backups/`).
- `env()` di luar direktori config pada command retensi wajah diganti
  `config('app.face_descriptor_retention_days')` (nilai env() menjadi
  null saat config ter-cache).

### Keamanan

- Sisa interpolasi SQL pada `whereRaw`/`DB::raw` di modul Denda,
  Persetujuan, Attendance, Riwayat, dan Lembur diganti placeholder binding.
- Perintah `db:backup` tetap memakai file kredensial 0600; kini backup
  benar-benar dapat dibuat di server Windows.

### Dihapus

- Method mati `KelasModel::getCatatanMapelBySiswa()` dan
  `getCatatanSiswaBySiswa()` (nol pemanggil; parameter `$id_kelas`
  diabaikan sehingga berpotensi membocorkan catatan semua kelas).
- Trait `CliOptionTrait` yang tidak terpakai di mana pun.
- Kandidat kelas mati `PresensiAdmin` pada CheckDendaCommand (sudah lama
  berganti nama menjadi `PresensiAdminController`).
