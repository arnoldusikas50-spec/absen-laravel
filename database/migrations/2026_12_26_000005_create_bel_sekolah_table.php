<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Bel Sekolah Otomatis:
 * Menyimpan jadwal bunyi bel (masuk, ganti jam, istirahat, upacara, pulang, lainnya)
 * yang dapat disinkronkan langsung dari `kelas_jadwal_mapel`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bel_sekolah')) {
            Schema::create('bel_sekolah', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('nama', 100);
                // 0 = semua hari aktif, 1 = Senin .. 7 = Minggu
                $table->unsignedTinyInteger('hari')->default(0);
                $table->string('jam', 5); // HH:MM
                $table->string('jenis', 30)->default('ganti_jam');
                $table->string('pesan_tts', 255)->nullable();
                $table->string('nada', 30)->default('chime'); // chime, classic, urgent, soft
                $table->unsignedTinyInteger('durasi_detik')->default(5);
                $table->boolean('aktif')->default(true);
                $table->date('last_rung_date')->nullable();
                $table->dateTime('created_at')->nullable()->useCurrent();
                $table->dateTime('updated_at')->nullable()->useCurrent();

                $table->index(['aktif', 'hari', 'jam'], 'bel_sekolah_aktif_hari_jam_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bel_sekolah');
    }
};
