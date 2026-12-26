<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pencatatan pembayaran denda siswa.
 *
 * Satu baris = satu transaksi penerimaan uang (cicilan = beberapa baris).
 * Pembatalan mengubah status menjadi 'batal', baris tidak dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('absensi_pembayaran_denda_siswa')) {
            return;
        }

        Schema::create('absensi_pembayaran_denda_siswa', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_general_ci';

            $table->increments('id');
            $table->unsignedInteger('id_siswa');
            $table->integer('id_kelas')->nullable();
            $table->integer('bulan');
            $table->integer('tahun');
            $table->decimal('total_denda', 15, 2)->default(0);
            $table->decimal('nominal_bayar', 15, 2)->default(0);
            $table->string('metode_bayar', 20)->default('TUNAI');
            $table->string('status', 20)->default('lunas');
            $table->text('keterangan')->nullable();
            $table->date('tanggal_bayar')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->unsignedInteger('paid_by')->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index(['id_siswa', 'tahun', 'bulan'], 'idx_bayar_denda_siswa_periode');
            $table->index('id_siswa', 'idx_bayar_denda_siswa');
            $table->unique('idempotency_key', 'uniq_bayar_denda_siswa_idempotency');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absensi_pembayaran_denda_siswa');
    }
};
