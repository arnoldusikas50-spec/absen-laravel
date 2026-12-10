<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Koreksi tipe presensi_siswa.id_kelas agar FK fk_presensi_kelas bisa
     * terpasang: PK master_kelas.id_kelas dari dump produksi bertipe
     * INT signed (int(11)), sedangkan migration 2026_12_10_170257
     * mengubah kolom ini menjadi INT UNSIGNED — FK dengan signedness
     * berbeda selalu ditolak MySQL (errno 150). Migration ini
     * mengembalikan kolom ke INT signed lalu memasang FK guarded yang
     * sama. Pada database baru (170257 belum sempat mengubah apa pun
     * secara efektif) urutan ini tetap benar dan idempoten.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        if (! Schema::hasTable('presensi_siswa') || ! Schema::hasTable('master_kelas')
            || ! Schema::hasColumn('presensi_siswa', 'id_kelas')) {
            return;
        }

        $existing = collect(Schema::getForeignKeys('presensi_siswa'))->pluck('name')->all();
        if (in_array('fk_presensi_kelas', $existing, true)) {
            return;
        }

        $orphans = (int) DB::table('presensi_siswa')
            ->leftJoin('master_kelas', 'master_kelas.id_kelas', '=', 'presensi_siswa.id_kelas')
            ->whereNotNull('presensi_siswa.id_kelas')
            ->whereNull('master_kelas.id_kelas')
            ->count();

        if ($orphans > 0) {
            Log::warning("[migration fk presensi] presensi_siswa.id_kelas: {$orphans} baris orphan, FK fk_presensi_kelas dilewati. Bersihkan data orphan lalu tambahkan FK secara manual.");

            return;
        }

        try {
            DB::statement('ALTER TABLE `presensi_siswa` MODIFY `id_kelas` INT NOT NULL');
        } catch (Throwable $e) {
            Log::warning("[migration fk presensi] presensi_siswa.id_kelas: ALTER kolom gagal ({$e->getMessage()}), FK fk_presensi_kelas dilewati.");

            return;
        }

        try {
            Schema::table('presensi_siswa', function (Blueprint $blueprint): void {
                $blueprint->foreign('id_kelas', 'fk_presensi_kelas')
                    ->references('id_kelas')->on('master_kelas');
                // restrictOnDelete = default (NO ACTION), tidak perlu dipanggil.
            });
            Log::info('[migration fk presensi] fk_presensi_kelas terpasang.');
        } catch (Throwable $e) {
            Log::warning("[migration fk presensi] presensi_siswa.id_kelas: tambah FK fk_presensi_kelas gagal ({$e->getMessage()}), dilewati.");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('presensi_siswa')) {
            return;
        }

        $existing = collect(Schema::getForeignKeys('presensi_siswa'))->pluck('name')->all();

        if (in_array('fk_presensi_kelas', $existing, true)) {
            Schema::table('presensi_siswa', function (Blueprint $blueprint): void {
                $blueprint->dropForeign('fk_presensi_kelas');
            });
        }
    }
};
