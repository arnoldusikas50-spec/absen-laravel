<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lampiran bukti pengajuan izin siswa dari portal orang tua, disimpan
 * di disk privat dengan path relatif 'izin-siswa/<hashName>'.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('izin_siswa_pengajuan', function (Blueprint $table) {
            if (! Schema::hasColumn('izin_siswa_pengajuan', 'bukti')) {
                $table->string('bukti', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('izin_siswa_pengajuan', function (Blueprint $table) {
            if (Schema::hasColumn('izin_siswa_pengajuan', 'bukti')) {
                $table->dropColumn('bukti');
            }
        });
    }
};
