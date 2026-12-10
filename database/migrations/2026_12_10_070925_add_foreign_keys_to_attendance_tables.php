<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Foreign key lanjutan untuk tabel presensi (guarded, MySQL saja).
     *
     * Setiap FK dicek orphan-nya lebih dulu: bila ada baris yatim, FK itu
     * dilewati dengan peringatan di log agar migration tidak gagal di
     * tengah deploy. Bersihkan orphan lalu tambahkan FK secara manual.
     *
     * Sengaja TIDAK ikut:
     * - presensi_siswa.id_siswa / kelas_siswa.id_siswa -> master_siswa:
     *   id_siswa bukan unique key tersendiri (PK master_siswa komposit
     *   [id_siswa, uid, nisn, nis] dari dump produksi), sehingga tidak
     *   bisa menjadi target FK yang sah.
     * - absensi_harian.id_guru: memakai sentinel 0 untuk baris non-guru.
     *
     * Audit data lokal saat migration ini ditulis: user_id & izin_id &
     * kelas_siswa.id_kelas bersih (0 orphan); presensi_siswa.id_kelas
     * (27 orphan) dan lokasi_id (22 orphan) dilewati guard.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // user_id di absensi_harian bertipe INT signed sedangkan users.id
        // INT UNSIGNED: samakan dulu (semua nilai id memang positif),
        // tetapi hanya bila FK-nya jadi dipasang.
        $this->addForeignKeyGuarded(
            'absensi_harian', 'user_id', 'users', 'id', 'fk_harian_user',
            'restrictOnDelete',
            'ALTER TABLE `absensi_harian` MODIFY `user_id` INT UNSIGNED NOT NULL',
        );

        $this->addForeignKeyGuarded(
            'absensi_harian', 'izin_id', 'absensi_izin', 'id', 'fk_harian_izin',
            'nullOnDelete',
        );

        $this->addForeignKeyGuarded(
            'presensi_siswa', 'id_kelas', 'master_kelas', 'id_kelas', 'fk_presensi_kelas',
            'restrictOnDelete',
            'ALTER TABLE `presensi_siswa` MODIFY `id_kelas` INT UNSIGNED NOT NULL',
        );

        $this->addForeignKeyGuarded(
            'presensi_siswa', 'lokasi_id', 'absensi_lokasi', 'id', 'fk_presensi_lokasi',
            'nullOnDelete',
            'ALTER TABLE `presensi_siswa` MODIFY `lokasi_id` INT UNSIGNED NULL DEFAULT NULL',
        );

        $this->addForeignKeyGuarded(
            'kelas_siswa', 'id_kelas', 'master_kelas', 'id_kelas', 'fk_kelassiswa_kelas',
            'restrictOnDelete',
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach ([
            ['absensi_harian', ['fk_harian_user', 'fk_harian_izin']],
            ['presensi_siswa', ['fk_presensi_kelas', 'fk_presensi_lokasi']],
            ['kelas_siswa', ['fk_kelassiswa_kelas']],
        ] as [$table, $names]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = collect(Schema::getForeignKeys($table))->pluck('name')->all();

            Schema::table($table, function (Blueprint $blueprint) use ($existing, $names): void {
                foreach ($names as $name) {
                    if (in_array($name, $existing, true)) {
                        $blueprint->dropForeign($name);
                    }
                }
            });
        }
    }

    private function addForeignKeyGuarded(
        string $table,
        string $column,
        string $refTable,
        string $refColumn,
        string $name,
        string $onDelete,
        ?string $preAlterUnsigned = null,
    ): void {
        if (! Schema::hasTable($table) || ! Schema::hasTable($refTable)
            || ! Schema::hasColumn($table, $column) || ! Schema::hasColumn($refTable, $refColumn)) {
            return;
        }

        $existing = collect(Schema::getForeignKeys($table))->pluck('name')->all();
        if (in_array($name, $existing, true)) {
            return;
        }

        $orphans = (int) DB::table($table)
            ->leftJoin($refTable, $refTable.'.'.$refColumn, '=', $table.'.'.$column)
            ->whereNotNull($table.'.'.$column)
            ->whereNull($refTable.'.'.$refColumn)
            ->count();

        if ($orphans > 0) {
            Log::warning("[migration fk presensi] {$table}.{$column}: {$orphans} baris orphan, FK {$name} dilewati. Bersihkan data orphan lalu tambahkan FK secara manual.");

            return;
        }

        try {
            if ($preAlterUnsigned !== null) {
                DB::statement($preAlterUnsigned);
            }
        } catch (Throwable $e) {
            Log::warning("[migration fk presensi] {$table}.{$column}: ALTER kolom gagal ({$e->getMessage()}), FK {$name} dilewati.");

            return;
        }

        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column, $refTable, $refColumn, $name, $onDelete): void {
                $foreign = $blueprint->foreign($column, $name)->references($refColumn)->on($refTable);

                if ($onDelete === 'nullOnDelete') {
                    $foreign->nullOnDelete();
                } elseif ($onDelete === 'cascadeOnDelete') {
                    $foreign->cascadeOnDelete();
                }
                // restrictOnDelete = default (NO ACTION), tidak perlu dipanggil.
            });
        } catch (Throwable $e) {
            Log::warning("[migration fk presensi] {$table}.{$column}: tambah FK {$name} gagal ({$e->getMessage()}), dilewati.");
        }
    }
};
