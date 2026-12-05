<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Izin pulang awal (sakit/berhalangan): guru checkout lebih awal
        // dengan alasan, status_pulang tetap 'EARLY' sebagai fakta, dan
        // penalti pulang awal ditahan sampai admin memutuskan.
        // NULL = tanpa pengajuan; pending/approved = denda ditahan;
        // rejected = penalti pulang awal berlaku normal.
        // Idempotent: instalasi lama sudah ditambal lewat patchAbsensiHarianTable().
        if (! Schema::hasTable('absensi_harian')) {
            return;
        }

        Schema::table('absensi_harian', function (Blueprint $table) {
            if (! Schema::hasColumn('absensi_harian', 'izin_pulang_status')) {
                $table->string('izin_pulang_status', 20)->nullable()->after('poin_penalti_pulang');
            }
            if (! Schema::hasColumn('absensi_harian', 'izin_pulang_keterangan')) {
                $table->string('izin_pulang_keterangan', 500)->nullable()->after('izin_pulang_status');
            }
            if (! Schema::hasColumn('absensi_harian', 'izin_pulang_decided_at')) {
                $table->dateTime('izin_pulang_decided_at')->nullable()->after('izin_pulang_keterangan');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('absensi_harian')) {
            return;
        }

        Schema::table('absensi_harian', function (Blueprint $table) {
            $drop = array_values(array_filter([
                Schema::hasColumn('absensi_harian', 'izin_pulang_status') ? 'izin_pulang_status' : null,
                Schema::hasColumn('absensi_harian', 'izin_pulang_keterangan') ? 'izin_pulang_keterangan' : null,
                Schema::hasColumn('absensi_harian', 'izin_pulang_decided_at') ? 'izin_pulang_decided_at' : null,
            ]));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
