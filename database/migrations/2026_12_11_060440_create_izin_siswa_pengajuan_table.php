<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengajuan izin/sakit siswa oleh orang tua dari portal ortu.
 * Status pending sampai admin menyetujui; persetujuan menulis status
 * IZIN/SAKIT ke presensi_siswa untuk tanggal yang belum tercatat hadir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('izin_siswa_pengajuan')) {
            Schema::create('izin_siswa_pengajuan', function (Blueprint $table): void {
                $table->id();
                $table->integer('id_siswa');
                $table->unsignedInteger('user_ortu_id');
                $table->date('tgl_mulai');
                $table->date('tgl_selesai');
                $table->enum('jenis', ['izin', 'sakit'])->default('izin');
                $table->string('keterangan', 500)->nullable();
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
                $table->unsignedInteger('processed_by')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->string('admin_note', 500)->nullable();
                $table->timestamps();
                $table->index(['id_siswa', 'status']);
                $table->index(['user_ortu_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('izin_siswa_pengajuan');
    }
};
