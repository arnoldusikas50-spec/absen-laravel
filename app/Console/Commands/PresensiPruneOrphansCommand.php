<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pembersih referensi yatim presensi_siswa (id_kelas & lokasi_id) agar
 * foreign key fk_presensi_kelas / fk_presensi_lokasi bisa dipasang oleh
 * migration 2026_12_10_170257_add_presensi_siswa_foreign_keys.
 *
 *   php artisan presensi:prune-orphans                     (dry-run, hanya laporan)
 *   php artisan presensi:prune-orphans --execute           (lokasi_id yatim -> NULL)
 *   php artisan presensi:prune-orphans --execute --delete-orphan-kelas
 *                                                          (baris id_kelas yatim dihapus)
 *
 * Backup database SEBELUM menjalankan --execute. id_kelas bersifat
 * NOT NULL sehingga barisnya tidak bisa di-NULL-kan; penghapusan hanya
 * dengan flag eksplisit --delete-orphan-kelas.
 */
class PresensiPruneOrphansCommand extends Command
{
    protected $signature = 'presensi:prune-orphans {--execute : Terapkan perubahan (default hanya laporan)} {--delete-orphan-kelas : Hapus baris presensi_siswa dengan id_kelas yatim (wajib bersama --execute)}';

    protected $description = 'Laporkan dan bersihkan referensi yatim presensi_siswa.id_kelas / lokasi_id';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->error('Command ini hanya untuk MySQL/MariaDB (driver saat ini: '.DB::getDriverName().').');

            return self::FAILURE;
        }

        if (! Schema::hasTable('presensi_siswa')) {
            $this->error('Tabel presensi_siswa tidak ditemukan.');

            return self::FAILURE;
        }

        $execute = (bool) $this->option('execute');
        $deleteKelas = (bool) $this->option('delete-orphan-kelas');

        if ($deleteKelas && ! $execute) {
            $this->error('--delete-orphan-kelas hanya berlaku bersama --execute.');

            return self::FAILURE;
        }

        $this->pruneKolom(
            'lokasi_id',
            'absensi_lokasi',
            'id',
            $execute ? 'null' : 'dry',
        );

        $this->pruneKolom(
            'id_kelas',
            'master_kelas',
            'id_kelas',
            $execute && $deleteKelas ? 'delete' : 'dry',
        );

        if (! $execute) {
            $this->warn('Dry-run: tidak ada perubahan. Jalankan dengan --execute untuk menerapkan (backup DB dulu).');
        }

        return self::SUCCESS;
    }

    /**
     * @param  string  $mode  dry|null|delete
     */
    private function pruneKolom(string $kolom, string $refTable, string $refColumn, string $mode): void
    {
        if (! Schema::hasColumn('presensi_siswa', $kolom) || ! Schema::hasTable($refTable)) {
            $this->warn("{$kolom}: tabel/kolom tidak tersedia, dilewati.");

            return;
        }

        $query = DB::table('presensi_siswa as ps')
            ->leftJoin($refTable, $refTable.'.'.$refColumn, '=', 'ps.'.$kolom)
            ->whereNotNull('ps.'.$kolom)
            ->whereNull($refTable.'.'.$refColumn);

        $count = (clone $query)->count('ps.id');

        if ($count === 0) {
            $this->info("{$kolom}: bersih (0 orphan).");

            return;
        }

        $sampleIds = (clone $query)
            ->select('ps.id')
            ->orderBy('ps.id', 'asc')
            ->limit(10)
            ->pluck('ps.id')
            ->all();

        $this->warn("{$kolom}: {$count} baris orphan (contoh id presensi_siswa: ".implode(', ', array_map(static fn ($id): string => is_scalar($id) ? (string) $id : '?', $sampleIds)).').');

        if ($mode === 'dry') {
            if ($kolom === 'id_kelas') {
                $this->line('  id_kelas NOT NULL: hanya bisa dibersihkan dengan --execute --delete-orphan-kelas (baris dihapus).');
            } else {
                $this->line('  Jalankan --execute untuk meng-NULL-kan referensi ini.');
            }

            return;
        }

        DB::transaction(function () use ($query, $kolom, $mode, $count): void {
            if ($mode === 'null') {
                (clone $query)->update(['ps.'.$kolom => null]);
                $this->info("{$kolom}: {$count} baris di-NULL-kan.");
            } else {
                $ids = (clone $query)->select('ps.id')->pluck('ps.id')->all();
                DB::table('presensi_siswa')->whereIn('id', $ids)->delete();
                $this->info("{$kolom}: {$count} baris yatim dihapus.");
            }
        });
    }
}
