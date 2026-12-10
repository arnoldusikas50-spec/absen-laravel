<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Cek kesehatan aplikasi dari cron server dan kirim alert Telegram bila gagal.
 *
 *   php artisan health:check
 *
 * logikanya di-inline di sini agar command tetap mandiri):
 *   database : SELECT 1 berhasil
 *   writable : storage/logs ada, bisa ditulis, + probe file (cache 60 dtk)
 *   disk     : sisa ruang storage/ > 200 MB
 *
 * Dijadwalkan tiap 10 menit — lihat routes/console.php.
 */
class HealthCheckCommand extends Command
{
    protected $signature = 'health:check';

    protected $description = 'Cek database/writable/disk/backup/failed_jobs, kirim Telegram bila gagal';

    public function handle(): int
    {
        // Setiap cek wajib fail-visible sendiri: satu cek yang crash tidak
        // boleh mematikan cek lain apalagi pengiriman alert.
        $results = [
            'database' => $this->aman('database', fn (): bool => $this->checkDatabase()),
            'writable' => $this->aman('writable', fn (): bool => $this->checkWritable()),
            'disk' => $this->aman('disk', fn (): bool => $this->checkDisk()),
            'backup' => $this->aman('backup', fn (): bool => $this->checkBackup()),
            'failed_jobs' => $this->aman('failed_jobs', fn (): bool => $this->checkFailedJobs()),
        ];

        $failed = array_keys(array_filter($results, static fn ($ok) => ! $ok));

        if (empty($failed)) {
            $this->info('OK: '.implode(', ', array_keys($results)).' sehat');

            return self::SUCCESS;
        }

        $msg = "🚨 <b>PEMERIKSAAN KESEHATAN SISTEM</b>\n\n"
            ."Yth. Administrator,\n\n"
            ."Kami sampaikan bahwa pemeriksaan kesehatan sistem menemukan gangguan pada komponen berikut:\n\n"
            .'• Komponen: '.implode(', ', $failed)."\n\n"
            ."Mohon segera melakukan pemeriksaan pada server absensi. Atas perhatiannya kami ucapkan terima kasih.\n\n"
            .'Dikirim pada '.date('d/m/Y H:i:s');

        if (! $this->bolehKirimAlert($failed)) {
            // Insiden yang sama jangan membanjiri grup admin tiap 10 menit;
            // exit code tetap FAILURE agar monitoring eksternal melihatnya.
            $this->line('Alert dilewati (sudah dikirim <30 menit lalu untuk gangguan yang sama)', 'warn');
            $this->error('FAIL: '.implode(', ', $failed));

            return self::FAILURE;
        }

        try {
            // Fallback WA bila TG mati: coba keduanya via method publik.
            $notif = new NotificationService;
            $sentTg = $notif->sendTelegram($msg);
            $sentWa = false;
            try {
                $sentWa = $notif->sendWhatsApp($msg);
            } catch (\Throwable $e2) {
                $sentWa = false;
            }
            $sent = $sentTg || $sentWa;
            $this->line($sent ? 'Alert terkirim (TG/WA)' : 'Gagal kirim alert TG+WA', $sent ? 'info' : 'error');
        } catch (\Throwable $e) {
            $this->error('Alert gagal: '.$e->getMessage());
        }

        $this->error('FAIL: '.implode(', ', $failed));

        // Exit non-zero agar pola `curl --fail || php artisan health:check`
        // dan monitoring cron bisa deteksi gagal (sebelumnya selalu exit 0).
        return self::FAILURE;
    }

    /** @param callable(): bool $check */
    private function aman(string $nama, callable $check): bool
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            Log::error('[health] cek '.$nama.' crash: '.$e->getMessage());

            return false;
        }
    }

    /** Jeda 30 menit per kombinasi komponen gagal — best-effort via cache. */
    /** @param list<string> $failed */
    private function bolehKirimAlert(array $failed): bool
    {
        $kunci = 'health_alert_'.md5(implode(',', $failed));
        try {
            if (Cache::get($kunci) !== null) {
                return false;
            }
            Cache::put($kunci, 1, 1800);
        } catch (\Throwable $e) {
            // Cache mati (mis. DB down): tetap kirim alert — jangan senyap
            // hanya karena alat dedupnya yang rusak.
            Log::error('[health] dedup alert gagal, tetap kirim: '.$e->getMessage());
        }

        return true;
    }

    /**
     * Backup terakhir tidak boleh lebih tua dari 36 jam. Folder aktif
     * storage/app/backups (DB UI); storage/backups dicek juga sebagai
     * warisan instalasi lama sebelum penyamaan folder.
     */
    private function checkBackup(): bool
    {
        $terbaru = 0;
        foreach ([storage_path('app/backups'), storage_path('backups')] as $dir) {
            $kandidat = array_merge(glob($dir.'/db_*.sql.gz') ?: [], glob($dir.'/db_*.sql.gz.enc') ?: []);
            foreach ($kandidat as $file) {
                $mtime = @filemtime($file);
                if ($mtime !== false && $mtime > $terbaru) {
                    $terbaru = $mtime;
                }
            }
        }
        if ($terbaru === 0) {
            Log::error('[health] backup: tidak ditemukan db_*.sql.gz sama sekali');

            return false;
        }
        if (time() - $terbaru > 36 * 3600) {
            Log::error('[health] backup terakhir berumur '.round((time() - $terbaru) / 3600, 1).' jam (>36 jam)');

            return false;
        }

        return true;
    }

    /** Job antrean yang gagal dalam 24 jam terakhir menandakan worker/gateway bermasalah. */
    private function checkFailedJobs(): bool
    {
        if (! Schema::hasTable('failed_jobs')) {
            return true;
        }
        $sejak = date('Y-m-d H:i:s', time() - 24 * 3600);
        $gagal = (int) DB::table('failed_jobs')->where('failed_at', '>=', $sejak)->count();
        if ($gagal > 0) {
            Log::error('[health] failed_jobs 24 jam terakhir: '.$gagal);
        }

        return $gagal === 0;
    }

    private function checkDatabase(): bool
    {
        try {
            DB::select('SELECT 1');

            return true;
        } catch (\Throwable $e) {
            Log::error('[health] database: '.$e->getMessage());

            return false;
        }
    }

    private function checkWritable(): bool
    {
        $dir = storage_path('logs');
        if (! is_dir($dir) || ! is_writable($dir)) {
            return false;
        }

        // Uji tulis nyata agar permission/disk penuh ketahuan sebelum request
        // user gagal — hasilnya di-cache 60 detik supaya setiap hit tidak
        // membuat & menghapus file. Seluruh akses cache dibungkus try/catch:
        // cache store-nya database, jadi justru saat DB mati Cache::get
        // melempar exception — dan health check tidak boleh crash sebelum
        // sempat mengirim alert tentang DB yang mati itu.
        try {
            $tersimpan = Cache::get('health_writable_probe');
            if ($tersimpan !== null) {
                return (bool) $tersimpan;
            }
        } catch (\Throwable $e) {
            Log::error('[health] cache probe writable gagal (lanjut probe file): '.$e->getMessage());
        }

        $probe = $dir.'/.health_probe';
        $wrote = @file_put_contents($probe, 'ok') !== false;
        if ($wrote) {
            @unlink($probe);
        }

        try {
            Cache::put('health_writable_probe', $wrote, 60);
        } catch (\Throwable $e) {
            Log::error('[health] cache tulis probe writable gagal: '.$e->getMessage());
        }

        return $wrote;
    }

    private function checkDisk(): bool
    {
        try {
            $free = @disk_free_space(storage_path());

            return $free === false ? true : $free > 200 * 1024 * 1024;
        } catch (\Throwable $e) {
            return true;
        }
    }
}
