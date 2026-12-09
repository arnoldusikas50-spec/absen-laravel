<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kolom-kolom yang historis menyimpan serialize() PHP, padahal semua
     * penulis di kode sudah lama memakai json_encode. Migration ini
     * mengonversi data lama menjadi JSON agar tidak ada lagi data
     * ter-serialize di database setelah deploy.
     *
     * Reader dual-format (JSON dulu, serialize lama) sengaja dipertahankan
     * sebagai fallback selama masa transisi.
     *
     * @var array<int, array{0: string, 1: string, 2: string}>
     */
    private array $columns = [
        // [tabel, kolom, primary key]
        ['jabatan_guru', 'mapel_kelas', 'id_jabatan_guru'],
        ['jabatan_guru', 'ekstra_kelas', 'id_jabatan_guru'],
        ['master_kelas', 'jumlah_siswa', 'id_kelas'],
        ['cbt_bank_soal', 'bank_kelas', 'id_bank'],
    ];

    public function up(): void
    {
        foreach ($this->columns as [$table, $column, $pk]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            DB::table($table)
                ->whereNotNull($column)
                ->chunkById(500, function ($rows) use ($table, $column, $pk): void {
                    foreach ($rows as $row) {
                        $raw = trim((string) $row->{$column});

                        if ($raw === '') {
                            continue;
                        }

                        // Sudah JSON yang valid: tidak diubah.
                        json_decode($raw, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            continue;
                        }

                        if ($raw === 'b:0;') {
                            $converted = '[]';
                        } else {
                            $unserialized = @unserialize($raw, ['allowed_classes' => false]);

                            if (! is_array($unserialized)) {
                                Log::warning("[migration serialize-to-json] {$table}.{$column} {$pk}={$row->{$pk}} tidak dapat dikonversi, dilewati.");

                                continue;
                            }

                            $converted = json_encode($unserialized);
                        }

                        DB::table($table)->where($pk, $row->{$pk})->update([$column => $converted]);
                    }
                }, $pk);
        }
    }

    public function down(): void
    {
        foreach ($this->columns as [$table, $column, $pk]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            DB::table($table)
                ->whereNotNull($column)
                ->chunkById(500, function ($rows) use ($table, $column, $pk): void {
                    foreach ($rows as $row) {
                        $raw = trim((string) $row->{$column});

                        if ($raw === '') {
                            continue;
                        }

                        $decoded = json_decode($raw, true);

                        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                            continue;
                        }

                        DB::table($table)->where($pk, $row->{$pk})->update([$column => serialize($decoded)]);
                    }
                }, $pk);
        }
    }
};
