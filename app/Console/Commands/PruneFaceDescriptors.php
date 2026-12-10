<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retensi data biometrik:
 *  1. Kosongkan payload face_descriptor pada face_registration_requests
 *     yang SUDAH diproses (approved/rejected) lebih tua dari N hari.
 *     Baris riwayat (status, admin, keterangan) tetap disimpan untuk audit.
 *  2. Hapus face_descriptor milik akun nonaktif (users.active != 1) yang
 *     sudah tidak aktif lebih dari N hari — patokan last_login karena tabel
 *     users tidak mencatat waktu penonaktifan.
 *
 * Pengajuan pending tidak disentuh. Akun nonaktif yang diaktifkan kembali
 * harus registrasi ulang wajahnya.
 */
class PruneFaceDescriptors extends Command
{
    protected $signature = 'face:prune-descriptors {--days= : Umur retensi pengajuan dalam hari (default: FACE_DESCRIPTOR_RETENTION_DAYS atau 90)} {--inactive-days= : Umur nonaktif sebelum descriptor dihapus (default: sama dengan --days)} {--dry-run : Tampilkan jumlah tanpa mengubah data}';

    protected $description = 'Hapus payload biometrik kedaluwarsa: pengajuan wajah terproses dan descriptor akun nonaktif';

    public function handle(): int
    {
        $daysOpt = $this->option('days');
        $daysCfg = config('app.face_descriptor_retention_days', 90);
        $days = is_numeric($daysOpt) ? (int) $daysOpt : (is_numeric($daysCfg) ? (int) $daysCfg : 90);
        $inactiveOpt = $this->option('inactive-days');
        $inactiveDays = is_numeric($inactiveOpt) ? (int) $inactiveOpt : $days;
        if ($days < 1 || $inactiveDays < 1) {
            $this->error('Retensi minimal 1 hari.');

            return self::FAILURE;
        }

        $this->pruneProcessedRequests($days);

        return $this->pruneInactiveUsers($inactiveDays);
    }

    /**
     * Kosongkan payload biometrik pada pengajuan yang sudah diproses.
     * Kolom NOT NULL — string kosong dipakai sebagai penanda ter-prune.
     */
    private function pruneProcessedRequests(int $days): void
    {
        if (! Schema::hasTable('face_registration_requests')
            || ! Schema::hasColumn('face_registration_requests', 'face_descriptor')) {
            $this->info('Tabel face_registration_requests belum tersedia.');

            return;
        }

        $cutoff = now()->subDays($days)->format('Y-m-d H:i:s');

        $query = DB::table('face_registration_requests')
            ->where('status', '!=', 'pending')
            ->whereNotNull('face_descriptor')
            ->where('face_descriptor', '!=', '')
            ->where('updated_at', '<', $cutoff);

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('Tidak ada payload biometrik pengajuan kedaluwarsa.');

            return;
        }

        if ($this->option('dry-run')) {
            $this->warn("[dry-run] {$count} payload pengajuan akan dikosongkan (diproses sebelum {$cutoff}).");

            return;
        }

        $query->update(['face_descriptor' => '']);

        $this->info("{$count} payload face_descriptor pada pengajuan dikosongkan (retensi {$days} hari).");
    }

    /**
     * Hapus descriptor akun nonaktif yang sudah lama tidak dipakai.
     * users tidak punya kolom waktu-nonaktif, jadi last_login dipakai
     * sebagai patokan terakhir akun itu aktif dipakai.
     */
    private function pruneInactiveUsers(int $days): int
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'face_descriptor')) {
            return self::SUCCESS;
        }

        $cutoffUnix = now()->subDays($days)->timestamp;

        $query = DB::table('users')
            ->whereNotNull('face_descriptor')
            ->where('face_descriptor', '!=', '')
            ->where(function ($q) {
                $q->where('active', 0)->orWhereNull('active');
            })
            ->where(function ($q) use ($cutoffUnix) {
                $q->whereNull('last_login')->orWhere('last_login', '<', $cutoffUnix);
            });

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('Tidak ada descriptor akun nonaktif kedaluwarsa.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn("[dry-run] {$count} descriptor akun nonaktif akan dihapus (nonaktif > {$days} hari).");

            return self::SUCCESS;
        }

        $query->update(['face_descriptor' => null]);

        $this->info("{$count} descriptor akun nonaktif dihapus (retensi {$days} hari).");

        return self::SUCCESS;
    }
}
