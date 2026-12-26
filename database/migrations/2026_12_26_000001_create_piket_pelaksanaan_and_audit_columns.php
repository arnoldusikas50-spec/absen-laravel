<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 1 sistem kepatuhan piket:
 * - Tabel `piket_pelaksanaan` untuk melacak status tugas per guru per tanggal.
 * - Kolom audit `created_by` dan `updated_by` pada `piket_tamu` dan `piket_kejadian`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('piket_pelaksanaan')) {
            Schema::create('piket_pelaksanaan', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->date('tanggal');
                $table->integer('id_guru');
                $table->integer('id_tp')->default(0);
                $table->integer('id_smt')->default(0);
                $table->string('status', 25)->default('BELUM');
                $table->dateTime('waktu_mulai')->nullable();
                $table->dateTime('waktu_selesai')->nullable();
                $table->unsignedInteger('jumlah_aksi')->default(0);
                $table->boolean('konfirmasi_nihil')->default(false);
                $table->text('catatan')->nullable();
                $table->text('catatan_akhir')->nullable();
                $table->integer('created_by')->nullable();
                $table->integer('updated_by')->nullable();
                $table->dateTime('created_at')->nullable()->useCurrent();
                $table->dateTime('updated_at')->nullable()->useCurrent();

                $table->unique(['tanggal', 'id_guru'], 'piket_pelaksanaan_tanggal_guru_unique');
                $table->index('tanggal', 'piket_pelaksanaan_tanggal_index');
                $table->index(['id_guru', 'status'], 'piket_pelaksanaan_guru_status_index');
            });
        }

        foreach (['piket_tamu', 'piket_kejadian'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            if (! Schema::hasColumn($tableName, 'created_by')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->integer('created_by')->nullable();
                });
            }
            if (! Schema::hasColumn($tableName, 'updated_by')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->integer('updated_by')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('piket_pelaksanaan');

        foreach (['piket_tamu', 'piket_kejadian'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            $drop = [];
            if (Schema::hasColumn($tableName, 'created_by')) {
                $drop[] = 'created_by';
            }
            if (Schema::hasColumn($tableName, 'updated_by')) {
                $drop[] = 'updated_by';
            }
            if (! empty($drop)) {
                Schema::table($tableName, function (Blueprint $table) use ($drop) {
                    $table->dropColumn($drop);
                });
            }
        }
    }
};
