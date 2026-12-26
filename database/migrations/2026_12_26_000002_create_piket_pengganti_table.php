<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 2 sistem kepatuhan piket:
 * Tabel `piket_pengganti` untuk mencatat penunjukan / tukar tugas piket
 * ketika guru yang terjadwal berhalangan (izin, sakit, cuti, dinas luar).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('piket_pengganti')) {
            Schema::create('piket_pengganti', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('tanggal');
                $table->integer('id_guru_asli');
                $table->integer('id_guru_pengganti');
                $table->string('alasan', 500)->nullable();
                $table->string('status', 20)->default('pending'); // pending, disetujui, ditolak
                $table->integer('diminta_oleh')->nullable();
                $table->integer('approved_by')->nullable();
                $table->dateTime('approved_at')->nullable();
                $table->string('catatan_admin', 500)->nullable();
                $table->dateTime('created_at')->nullable()->useCurrent();
                $table->dateTime('updated_at')->nullable()->useCurrent();

                $table->index(['tanggal', 'status'], 'piket_pengganti_tanggal_status_index');
                $table->index(['tanggal', 'id_guru_asli'], 'piket_pengganti_tanggal_asli_index');
                $table->index(['tanggal', 'id_guru_pengganti'], 'piket_pengganti_tanggal_pengganti_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('piket_pengganti');
    }
};
