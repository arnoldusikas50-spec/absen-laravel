<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Foreign key lanjutan presensi_siswa yang pada migration sebelumnya
     * (2026_12_10_070925) dilewati karena orphan: id_kelas (27 baris) dan
     * lokasi_id (22 baris) pada audit lokal. Migration ini dijalankan
     * setelah `php artisan presensi:prune-orphans --execute` membersihkan
     * orphan di server; guard yang sama tetap dipakai sehingga migration
     * tidak gagal bila orphan masih ada (FK dilewati + peringatan di log).
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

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
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('presensi_siswa')) {
            return;
        }

        $existing = collect(Schema::getForeignKeys('presensi_siswa'))->pluck('name')->all();

        Schema::table('presensi_siswa', function (Blueprint $blueprint) use ($existing): void {
            foreach (['fk_presensi_kelas', 'fk_presensi_lokasi'] as $name) {
                if (in_array($name, $existing, true)) {
                    $blueprint->dropForeign($name);
                }
            }
        });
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
