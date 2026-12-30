<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menyatukan perbaikan skema yang dulu dijalankan saat runtime
 * (initialize() model, patch*() controller, ensure*() service) ke migrasi.
 * Semua operasi diberi guard agar aman dijalankan di database yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addColumns('absensi_koreksi', [
            'requested_by' => fn (Blueprint $t) => $t->integer('requested_by')->nullable(),
        ]);

        $this->addColumns('absensi_qr', [
            'nama_event' => fn (Blueprint $t) => $t->string('nama_event', 255)->nullable(),
        ]);

        $this->addColumns('master_guru', [
            'fingerprint_uid' => fn (Blueprint $t) => $t->string('fingerprint_uid', 64)->nullable(),
            'tugas_tambahan' => fn (Blueprint $t) => $t->string('tugas_tambahan', 100)->nullable(),
        ]);

        $this->addColumns('master_siswa', [
            'fingerprint_uid' => fn (Blueprint $t) => $t->string('fingerprint_uid', 64)->nullable(),
        ]);

        $this->addColumns('users', [
            'tugas_tambahan' => fn (Blueprint $t) => $t->string('tugas_tambahan', 100)->nullable(),
        ]);

        if (! Schema::hasTable('sync_jobs')) {
            Schema::create('sync_jobs', function (Blueprint $table) {
                $table->increments('id');
                $table->string('type', 50);
                $table->json('payload');
                $table->string('status', 20)->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('max_attempts')->default(3);
                $table->text('last_error')->nullable();
                $table->text('result')->nullable();
                $table->dateTime('available_at')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'available_at'], 'status_available');
            });
        }

        // Kategori disiplin bawaan dulu di-seed oleh PoinSiswaModel saat runtime.
        if (Schema::hasTable('disiplin_kategori') && DB::table('disiplin_kategori')->count() === 0) {
            $defaults = [
                ['Terlambat masuk sekolah', 'PELANGGARAN', 5],
                ['Tidak memakai seragam lengkap/atribut', 'PELANGGARAN', 5],
                ['Tidak mengerjakan tugas/PR', 'PELANGGARAN', 5],
                ['Keluar kelas tanpa izin', 'PELANGGARAN', 10],
                ['Merokok di lingkungan sekolah', 'PELANGGARAN', 25],
                ['Berkelahi / tawuran', 'PELANGGARAN', 50],
                ['Bolos sekolah', 'PELANGGARAN', 25],
                ['Membawa HP tanpa izin', 'PELANGGARAN', 10],
                ['Juara lomba / prestasi akademik', 'PENGHARGAAN', 20],
                ['Prestasi non-akademik / ekstrakurikuler', 'PENGHARGAAN', 15],
                ['Membantu kegiatan sekolah', 'PENGHARGAAN', 10],
                ['Hafalan / prestasi tahfidz', 'PENGHARGAAN', 15],
            ];
            $now = date('Y-m-d H:i:s');
            $rows = [];
            foreach ($defaults as [$nama, $jenis, $bobot]) {
                $rows[] = [
                    'nama' => $nama,
                    'jenis' => $jenis,
                    'bobot' => $bobot,
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('disiplin_kategori')->insert($rows);
        }
    }

    public function down(): void
    {
        // Kolom dan tabel ini sudah menjadi bagian skema resmi; tidak dihapus
        // saat rollback agar data instalasi lama tidak hilang.
    }

    /**
     * @param  array<string, callable(Blueprint): mixed>  $columns
     */
    private function addColumns(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $name => $definition) {
            if (! Schema::hasColumn($table, $name)) {
                Schema::table($table, function (Blueprint $blueprint) use ($definition) {
                    $definition($blueprint);
                });
            }
        }
    }
};
