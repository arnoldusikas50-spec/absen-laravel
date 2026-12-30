<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ---------------------------------------------------------------------------
// Zona aplikasi Asia/Makassar; jadwal memakai ->timezone() eksplisit agar tetap
// konsisten. Syarat server: satu baris crontab `* * * * * php artisan schedule:run`
// ---------------------------------------------------------------------------

// Semua jadwal memakai withoutOverlapping(): trigger manual operator yang
// overlap dengan jadwal tidak boleh menjalankan job yang sama dua kali
// (paling berbahaya: dua db:backup menulis file yang sama).

// Health check tiap 10 menit (diam saat sehat, alert Telegram saat gagal).
Schedule::command('health:check')->everyTenMinutes()->withoutOverlapping()->timezone('Asia/Makassar');

// Backup database, tiap hari 02:00.
Schedule::command('db:backup')->dailyAt('02:00')->withoutOverlapping()->timezone('Asia/Makassar');

// 03:30, setelah backup 02:00. (Tidak ada di crontab, hanya jadwal saran.)
Schedule::command('logs:prune')->dailyAt('03:30')->withoutOverlapping()->timezone('Asia/Makassar');

// 03:45 — retensi biometrik: kosongkan face_descriptor pada pengajuan wajah
// yang sudah diproses > FACE_DESCRIPTOR_RETENTION_DAYS hari (default 90),
// dan hapus descriptor milik akun nonaktif yang sudah > 90 hari tak dipakai.
Schedule::command('face:prune-descriptors')->dailyAt('03:45')->withoutOverlapping()->timezone('Asia/Makassar');

// Ucapan Selamat Ulang Tahun Guru — tiap hari 06:30 WITA
Schedule::command('cron:ulang-tahun')->dailyAt('06:30')->withoutOverlapping()->timezone('Asia/Makassar');

// ---------------------------------------------------------------------------
// Job /cron/* — dijalankan in-process lewat `cron:run` (tanpa curl, DNS, dan
// CRON_SECRET_KEY). Jam & parameter mengikuti jadwal yang terdaftar di sini.
// ---------------------------------------------------------------------------

// CRONTAB #1 — Ucapan selamat pagi.
Schedule::command('cron:run ucapan-pagi')->dailyAt('07:00')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #2 — Ucapan pulang (hari kerja saja).
Schedule::command('cron:run ucapan-sore')->dailyAt('15:00')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #3 — Proses harian: ALPHA, surat teguran, lupa checkout.
Schedule::command('cron:run daily')->dailyAt('18:00')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #3b — Rekap laporan piket harian.
Schedule::command('cron:run rekap-piket')->dailyAt('18:30')->withoutOverlapping()->timezone('Asia/Makassar');

// Pengingat personal tugas piket (pagi, siang, menjelang pulang) & finalisasi harian.
Schedule::command('cron:run piket-reminder --tahap=pagi')->dailyAt('06:45')->withoutOverlapping()->timezone('Asia/Makassar');
Schedule::command('cron:run piket-reminder --tahap=siang')->dailyAt('11:00')->withoutOverlapping()->timezone('Asia/Makassar');
Schedule::command('cron:run piket-reminder --tahap=sore')->dailyAt('14:30')->withoutOverlapping()->timezone('Asia/Makassar');
Schedule::command('cron:run piket-finalisasi')->dailyAt('18:20')->withoutOverlapping()->timezone('Asia/Makassar');

// Push web saat bel jenis ganti_jam berbunyi: jadwal mengajar, guru piket,
// dan pengumuman bel ganti jam. Dicek tiap menit (toleransi 5 menit).
Schedule::command('cron:run bel-ganti-jam')->everyMinute()->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #4 — Rekap denda mingguan (Sabtu).
Schedule::command('cron:run weekly-denda')->weeklyOn(6, '18:05')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #5 — PDF presensi + denda bulan lalu (tgl 1).
Schedule::command('cron:run monthly-pdf')->monthlyOn(1, '07:10')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #5b — Bonus skor bulanan bulan lalu ke poin_history (tgl 1).
Schedule::command('points:finalize-monthly-bonus')->monthlyOn(1, '00:05')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #6 — Rekap semester ganjil (1 Juli).
Schedule::command('cron:run semester-recap --semester=1 --tahun='.date('Y'))
    ->yearlyOn(7, 1, '19:00')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #7 — Rekap semester genap (2 Januari, tahun ajaran sebelumnya).
Schedule::command('cron:run semester-recap --semester=2 --tahun='.(date('Y') - 1))
    ->yearlyOn(1, 2, '19:00')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #8 — Hitung ulang poin siswa.
Schedule::command('cron:run poin-siswa')->dailyAt('19:30')->withoutOverlapping()->timezone('Asia/Makassar');

// CRONTAB #9 — Apel kesadaran (tgl 16).
Schedule::command('cron:run apel-kesadaran')->monthlyOn(16, '19:00')->withoutOverlapping()->timezone('Asia/Makassar');

// ---------------------------------------------------------------------------
//  - dapodik:sync — auto-sync Dapodik NONAKTIF; aktifkan di pengaturan Dapodik
//    dulu, baru tambahkan jadwal bila dibutuhkan.
//  - sync:worker — daemon kontinu, jalankan sebagai proses latar / systemd,
//    bukan lewat scheduler.
//  - check:denda, cron:notif-log, db:setup_audit, absensi:single-setting,
//    teguran:audit, denda:sync-siswa, wa:bulk — manual / diagnostik / sekali
//    jalan, tanpa jadwal cron.
//  - mark-alpha dan ulang-tahun tetap tersedia lewat /cron/* (mark-alpha
//    sudah tercakup `daily`; ulang-tahun memakai `cron:ulang-tahun` 06:30).
//  - face:encrypt-descriptors — sekali jalan untuk mengenkripsi data lama,
//    tanpa jadwal cron.
// ---------------------------------------------------------------------------
