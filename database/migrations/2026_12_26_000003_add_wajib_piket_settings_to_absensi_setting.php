<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 3 sistem kepatuhan piket:
 * Menambahkan pengaturan opt-in gerbang wajib piket sebelum absen pulang
 * pada tabel `absensi_setting`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('absensi_setting')) {
            return;
        }
        if (! Schema::hasColumn('absensi_setting', 'wajib_piket_sebelum_pulang')) {
            Schema::table('absensi_setting', function (Blueprint $table) {
                $table->boolean('wajib_piket_sebelum_pulang')->nullable()->default(0);
            });
        }
        if (! Schema::hasColumn('absensi_setting', 'piket_mode_sanksi')) {
            Schema::table('absensi_setting', function (Blueprint $table) {
                $table->string('piket_mode_sanksi', 20)->nullable()->default('blokir');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('absensi_setting')) {
            return;
        }
        $drop = [];
        if (Schema::hasColumn('absensi_setting', 'wajib_piket_sebelum_pulang')) {
            $drop[] = 'wajib_piket_sebelum_pulang';
        }
        if (Schema::hasColumn('absensi_setting', 'piket_mode_sanksi')) {
            $drop[] = 'piket_mode_sanksi';
        }
        if (! empty($drop)) {
            Schema::table('absensi_setting', function (Blueprint $table) use ($drop) {
                $table->dropColumn($drop);
            });
        }
    }
};
