<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pasang tiga FK dari migration 2026_12_10_070925 yang tidak ada di
     * database ini (fk_harian_user, fk_harian_izin, fk_kelassiswa_kelas)
     * meski migration tersebut tercatat sudah dijalankan — database
     * tampaknya direstore dari dump yang diambil sebelum FK terpasang.
     * Guard orphan + try/catch yang sama dipakai: FK yang gagal dibuat
     * hanya dicatat sebagai peringatan, bukan menggagalkan deploy.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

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
