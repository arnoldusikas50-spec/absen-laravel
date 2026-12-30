<?php

namespace App\Http\Controllers\Concerns;

use App\Models\AuditLogModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper bersama CronJobController: validasi key, lock, idempotensi
 * notifikasi, audit, dan format kecil.
 */
trait CronSupportHelpers
{
    /**
     * Anti-tumpang-tindih untuk endpoint cron yang menulis.
     *
     * Dua jalan bersamaan — cron 18:00 yang masih berjalan plus operator yang
     * memanggil endpoint yang sama manual, atau dua baris crontab pada menit
     * yang sama — menilai baris yang sama dua kali: denda dan surat teguran
     * menjadi dobel.
     *
     * GET_LOCK melekat pada koneksi. Config DB memakai 'pConnect' => false,
     * jadi koneksi ditutup pada akhir request dan lock-nya lepas sendiri; itu
     * sebabnya tidak ada RELEASE_LOCK eksplisit di sini.
     *
     * @return bool true = silakan lanjut; false = proses lain masih memegang.
     */
    private function cobaKunci(string $nama): bool
    {
        try {
            $row = DB::connection()->select('SELECT GET_LOCK(?, 0) AS l', [$nama])[0] ?? null;
        } catch (\Throwable $e) {
            Log::error("[cron] GET_LOCK({$nama}) gagal: ".$e->getMessage());

            // Jangan sampai kerja cron berhenti hanya karena mekanisme lock-nya
            // bermasalah (mis. user DB tanpa hak SELECT_LOCK).
            return true;
        }

        if (static::intVal($row->l ?? 0) === 1) {
            return true;
        }

        Log::warning("[cron] {$nama} dilewati: proses lain masih memegang lock.");

        return false;
    }

    /**
     * Validasi secret key dari query string atau header Authorization.
     *
     * Fail-closed: bila CRON_SECRET_KEY kosong, semua request ditolak dan
     * keadaan dicatat critical di log. Endpoint cron mengubah data absensi
     * dan poin, jadi tidak boleh ada nilai default yang bisa ditebak.
     *
     * Rate limiting: maksimal 10 request per menit per IP + key,
     * mencegah brute-force terhadap secret key.
     */
    private function validateKey(): bool
    {
        // `cron:run` memanggil handler di proses yang sama: tidak ada request
        // jaringan yang perlu diautentikasi, dan CRON_SECRET_KEY boleh kosong.
        if ($this->internalRun) {
            return true;
        }

        // Key hanya dari header Authorization: Bearer <key>. Query string
        // tidak diterima agar secret tidak tercatat di URL/access log.
        $key = null;
        $authHeader = $this->request->header('Authorization');
        if ($authHeader !== null && str_starts_with($authHeader, 'Bearer ')) {
            $key = trim(substr(static::strVal($authHeader), 7));
        }

        $raw = config('services.cron.secret_key');
        $raw = is_string($raw) ? trim(static::strVal($raw)) : '';

        if ($raw === '') {
            static $sudahDilaporkan = false;
            if (! $sudahDilaporkan) {
                $sudahDilaporkan = true;
                Log::critical('[CronController] CRON_SECRET_KEY kosong di .env. Semua endpoint cron ditolak (fail-closed) sampai key diisi.');
            }

            return false;
        }

        if ($key === null || ! hash_equals($raw, is_string($key) ? $key : '')) {
            return false;
        }

        // Rate limiting: 10 request per menit per IP + key
        $ip = $this->request->ip() ?? 'unknown';
        $cacheKey = 'cron_rate_limit:'.md5($ip.':'.substr(static::strVal($raw), 0, 8));
        $count = static::intVal(Cache::get($cacheKey, 0));
        if ($count >= 10) {
            Log::warning('[CronController] rate limit terlampaui IP='.$ip);

            return false;
        }
        Cache::put($cacheKey, $count + 1, 60);

        return true;
    }

    /**
     * Nama hari Indonesia — salin mapping Guru\Piket::getHariIndo() yang
     * private, dipakai untuk roster piket (kolom piket_harian.hari berisi
     * "Senin", "Selasa", dst).
     */
    private function hariIndo(string $day): string
    {
        $days = [
            'Sunday' => 'Minggu',
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ];

        return $days[$day] ?? $day;
    }

    /**
     * Catat kegagalan notifikasi ke log aplikasi.
     *
     * Cron.log hanya berisi output endpoint; Log::error() memastikan penyebab
     * kegagalan juga tercatat di storage/logs/laravel.log.
     */
    private function logCronFailure(string $step, string $reason): void
    {
        Log::error('[Cron] '.$step.' GAGAL: '.$reason);
    }

    /**
     * Pesan Skip bila kedua kanal grup dimatikan di notif-config.
     *
     * Kembalikan null bila minimal satu kanal aktif (lanjut kirim).
     * Pesan sengaja TANPA kata 'GAGAL' supaya isSendFailure() false dan
     * endpoint membalas HTTP 200: mematikan channel adalah keputusan
     * admin yang sah, bukan kegagalan gateway.
     */
    private function grupDinonaktifkan(string $jenis, string $label): ?string
    {
        try {
            if ($this->notification->isGrupDisabled($jenis)) {
                return $label.' dilewati: channel TG Grup + WA Grup dinonaktifkan di Pengaturan → Channel Notifikasi.';
            }
        } catch (\Throwable $e) {
            // Fail-open: anggap aktif, biar notifyGrup yang memutuskan.
        }

        return null;
    }

    /**
     * Catat hasil satu pengiriman notifikasi cron.
     *
     * Tabel `cron_notifikasi_log` punya UNIQUE(jenis, periode), dan itu
     * yang bekerja sebagai penjaga. Percobaan berulang menaikkan
     * `percobaan`; hanya `terkirim = 1` yang menghentikan pengiriman
     * berikutnya. Kegagalan tidak mengunci periode — kalau begitu, satu
     * gateway yang down dua menit akan mematikan rekap selamanya.
     *
     * @return bool true bila baris tersimpan (termasuk saat percobaan ulang)
     */
    private function catatNotifikasiCron(string $jenis, string $periode, bool $terkirim, ?string $catatan = null): bool
    {
        $db = DB::connection();

        try {
            if (! Schema::hasTable('cron_notifikasi_log')) {
                return false; // migrasi belum dijalankan
            }

            $waktu = date('Y-m-d H:i:s');
            $terkirimInt = $terkirim ? 1 : 0;

            /*
             * INSERT ... ON DUPLICATE KEY UPDATE adalah atomik, jadi race
             * condition (dua proses cek baris secara bersamaan lalu keduanya
             * INSERT) tidak lagi menghasilkan duplicate entry pada
             * UNIQUE(jenis, periode).
             *
             * - Baris baru   : percobaan = 1
             * - Baris sudah ada: percobaan = percobaan + 1, terkirim/catatan/updated_at diupdate
             */
            $db->select('
                INSERT INTO cron_notifikasi_log
                    (jenis, periode, terkirim, percobaan, catatan, created_at, updated_at)
                VALUES (?, ?, ?, 1, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    terkirim  = VALUES(terkirim),
                    percobaan = percobaan + 1,
                    catatan   = VALUES(catatan),
                    updated_at = VALUES(updated_at)
            ', [
                $jenis,
                $periode,
                $terkirimInt,
                $catatan,
                $waktu,
                $waktu,
            ]);

            return true;
        } catch (\Throwable $e) {
            // Penjaga idempotensi tidak boleh menggagalkan pengiriman yang
            // sendiri bisa saja berhasil. Lebih baik kirim dobel daripada
            // tidak terkirim sama sekali — dan operator melihat log error ini.
            Log::error('[Cron] gagal mencatat idempotensi '.$jenis.'/'.$periode
                .': '.$e->getMessage());

            return false;
        }
    }

    /**
     * Apakah operator memang meminta pengiriman ulang?
     *
     * Endpoint manual (`/cron/daily-recap`, `/cron/weekly-denda`,
     * `/cron/monthly-pdf`) memakai `&force=1` untuk sengaja mengirim lagi
     * setelah memperbaiki masalah. Tanpa parameter ini, permintaan kedua
     * akan dilewati begitu saja karena penjaga idempotensi.
     */
    private function dimintaForce(): bool
    {
        $v = strtolower(trim((string) ($this->request->query('force') ?? '')));

        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Sudah pernah terkirim untuk (jenis, periode) ini?
     *
     * Hanya `terkirim = 1` yang dianggap selesai. Percobaan yang gagal
     * sengaja tidak dihitung supaya operator bisa mengirim ulang lewat
     * endpoint manual setelah memperbaiki masalahnya.
     */
    private function notifikasiCronTerkirim(string $jenis, string $periode): bool
    {
        $db = DB::connection();

        try {
            if (! Schema::hasTable('cron_notifikasi_log')) {
                return false;
            }
            $row = $db->table('cron_notifikasi_log')
                ->where('jenis', $jenis)
                ->where('periode', $periode)
                ->first();

            return $row !== null && static::intVal($row->terkirim) === 1;
        } catch (\Throwable $e) {
            Log::error('[Cron] gagal membaca idempotensi '.$jenis.'/'.$periode
                .': '.$e->getMessage());

            // Tidak diketahui != sudah terkirim. Mengirim ulang lebih baik
            // daripada diam-diam tidak mengirim.
            return false;
        }
    }

    private function namaBulanIndonesia(int $bulan): string
    {
        $nama = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        return $nama[$bulan] ?? static::strVal($bulan);
    }

    /**
     * Apakah string hasil kirim menandakan kegagalan?
     *
     * Dipakai agar endpoint cron tidak pernah balas HTTP 200 untuk pengiriman
     * yang gagal — pemantau cron menganggap sukses bila tidak ada HTTP 5xx.
     */
    private function isSendFailure(string $result): bool
    {
        return str_contains($result, 'GAGAL')
            || str_contains($result, 'gagal')
            || str_contains($result, 'Gagal');
    }

    /**
     * Catat aksi cron ke audit_logs.
     *
     * `table_name` diisi 'cron' dan `record_id` 0: aksi cron tidak
     * mengubah satu baris tabel tertentu, jadi tidak ada record yang bisa
     * direferensikan. Yang penting jejaknya terekam dan bisa dibaca admin.
     *
     * Semua kegagalan ditelan diam-diam dengan log — audit tidak boleh
     * menggagalkan proses yang sedang berjalan.
     */
    private function catatAudit(string $action, ?int $recordId = null): void
    {
        try {
            $model = new AuditLogModel;
            $model->log('cron', $recordId ?? 0, $action, null, null, null, null, 'cron otomatis');
        } catch (\Throwable $e) {
            Log::error('[Cron] gagal menulis audit log: '.$e->getMessage());
        }
    }
}
