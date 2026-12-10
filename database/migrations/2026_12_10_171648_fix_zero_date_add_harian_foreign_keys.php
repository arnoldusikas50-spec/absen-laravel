<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Perbaiki baris absensi_harian zero-date lalu pasang fk_harian_user
     * dan fk_harian_izin. Di database ini ALTER TABLE absensi_harian
     * selalu gagal (errno 1292) karena satu baris bawa tgl
     * '0000-00-00' + jam_masuk zero-datetime — warisan mode non-strict;
     * inilah penyebab FK dari migration 2026_12_10_070925 tidak pernah
     * terpasang di sini. Tanggal baris itu dipulihkan dari created_at
     * (baris IZIN manual; jam masuknya tidak diketahui -> NULL).
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('absensi_harian')) {
            return;
        }

        // Baris zero-date yang tanggal pulihannya sudah dimiliki baris sah
        // lain untuk user yang sama adalah duplikat gagal-simpan (unik
        // user_id+tgl) -> hapus. Sisanya diperbaiki dari created_at.
        $zeroRows = DB::table('absensi_harian')
            ->where('tgl', '0000-00-00')
            ->get(['id', 'user_id', 'created_at']);

        foreach ($zeroRows as $zero) {
            $targetDate = $zero->created_at !== null && $zero->created_at > '1000-01-01'
                ? substr((string) $zero->created_at, 0, 10)
                : null;

            $collision = $targetDate !== null && DB::table('absensi_harian')
                ->where('user_id', $zero->user_id)
                ->where('tgl', $targetDate)
                ->exists();

            if ($collision || $targetDate === null) {
                DB::table('absensi_harian')->where('id', $zero->id)->delete();
                Log::warning("[migration fk harian] baris zero-date id={$zero->id} dihapus (duplikat/tak bertanggal pulihan).");
            } else {
                DB::table('absensi_harian')->where('id', $zero->id)->update([
                    'tgl' => $targetDate,
                    'jam_masuk' => null,
                ]);
                Log::info("[migration fk harian] baris zero-date id={$zero->id} diperbaiki ke {$targetDate} dari created_at.");
            }
        }

        DB::table('absensi_harian')
            ->where('jam_masuk', '0000-00-00 00:00:00')
            ->update(['jam_masuk' => null]);

        $this->addForeignKeyGuarded(
            'absensi_harian', 'user_id', 'users', 'id', 'fk_harian_user',
            'restrictOnDelete',
            'ALTER TABLE `absensi_harian` MODIFY `user_id` INT UNSIGNED NOT NULL',
        );

        $this->addForeignKeyGuarded(
            'absensi_harian', 'izin_id', 'absensi_izin', 'id', 'fk_harian_izin',
            'nullOnDelete',
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('absensi_harian')) {
            return;
        }

        $existing = collect(Schema::getForeignKeys('absensi_harian'))->pluck('name')->all();

        Schema::table('absensi_harian', function (Blueprint $blueprint) use ($existing): void {
            foreach (['fk_harian_user', 'fk_harian_izin'] as $name) {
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
        if (! Schema::hasTable($refTable)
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
