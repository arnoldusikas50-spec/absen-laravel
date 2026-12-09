<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Membuat tabel untuk modul Kartu Anggota OSIS:
 * - osis_jabatan: daftar struktur jabatan OSIS (Ketua, Wakil, Sekretaris, dll.)
 * - osis_anggota: anggota OSIS yang terhubung ke master_siswa + jabatan + periode bakti
 * - osis_periode: masa bakti OSIS (tahun mulai - tahun selesai, pembina, dll.)
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        // ── osis_periode ────────────────────────────────────────────
        if (! Schema::hasTable('osis_periode')) {
            Schema::create('osis_periode', function (Blueprint $table) use ($driver) {
                if ($driver === 'mysql') {
                    $table->integer('id_periode')->autoIncrement();
                } else {
                    $table->increments('id_periode');
                }
                $table->string('nama_periode', 100)->nullable();
                $table->string('tahun_mulai', 10)->nullable();
                $table->string('tahun_selesai', 10)->nullable();
                $table->date('tanggal_mulai')->nullable();
                $table->date('tanggal_selesai')->nullable();
                $table->string('pembina', 100)->nullable();
                $table->string('nip_pembina', 30)->nullable();
                $table->string('ketua_umum', 100)->nullable();
                $table->text('motto')->nullable();
                $table->enum('status', ['aktif', 'nonaktif'])->default('aktif');
                $table->timestamps();
            });
        }

        // ── osis_jabatan ────────────────────────────────────────────
        if (! Schema::hasTable('osis_jabatan')) {
            Schema::create('osis_jabatan', function (Blueprint $table) use ($driver) {
                if ($driver === 'mysql') {
                    $table->integer('id_jabatan')->autoIncrement();
                } else {
                    $table->increments('id_jabatan');
                }
                $table->string('nama_jabatan', 100);
                $table->string('singkatan', 20)->nullable();
                $table->integer('urutan')->default(0);
                $table->text('deskripsi')->nullable();
                $table->timestamps();
            });
        }

        // ── osis_anggota ────────────────────────────────────────────
        if (! Schema::hasTable('osis_anggota')) {
            Schema::create('osis_anggota', function (Blueprint $table) use ($driver) {
                if ($driver === 'mysql') {
                    $table->integer('id_anggota')->autoIncrement();
                } else {
                    $table->increments('id_anggota');
                }
                $table->integer('id_siswa');
                $table->integer('id_jabatan')->nullable();
                $table->integer('id_periode')->nullable();
                $table->string('id_tp', 30)->nullable();
                $table->string('id_smt', 30)->nullable();
                $table->string('no_anggota', 30)->nullable();
                $table->date('tanggal_bergabung')->nullable();
                $table->date('tanggal_selesai')->nullable();
                $table->enum('status', ['aktif', 'nonaktif', 'alumni'])->default('aktif');
                $table->text('catatan')->nullable();
                $table->timestamps();

                if ($driver === 'mysql') {
                    $table->index('id_siswa', 'osis_anggota_id_siswa_index');
                    $table->index('id_jabatan', 'osis_anggota_id_jabatan_index');
                    $table->index('id_periode', 'osis_anggota_id_periode_index');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('osis_anggota');
        Schema::dropIfExists('osis_jabatan');
        Schema::dropIfExists('osis_periode');
    }
};
