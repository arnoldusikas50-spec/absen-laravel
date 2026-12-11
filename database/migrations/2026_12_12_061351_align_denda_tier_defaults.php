<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Samakan default kolom denda_tier_* dengan fallback kode (100/200/500).
     *
     * Migrasi konsolidasi awal membuat kolom dengan default 1000/2000/5000
     * untuk instalasi fresh, sementara semua jalur kode memakai fallback
     * 100/200/500 bila kolom kosong — dua jalur instalasi bisa berbeda
     * tarif 10x. Default kolom hanya berlaku untuk baris baru; nilai yang
     * sudah tersimpan di absensi_setting tidak diubah migrasi ini.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! Schema::hasTable('absensi_setting')) {
            return;
        }

        foreach (['denda_tier_1' => 100, 'denda_tier_2' => 200, 'denda_tier_3' => 500] as $kolom => $default) {
            if (Schema::hasColumn('absensi_setting', $kolom)) {
                Schema::table('absensi_setting', function (Blueprint $table) use ($kolom, $default): void {
                    $table->integer($kolom)->nullable()->default($default)->change();
                });
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! Schema::hasTable('absensi_setting')) {
            return;
        }

        foreach (['denda_tier_1' => 1000, 'denda_tier_2' => 2000, 'denda_tier_3' => 5000] as $kolom => $default) {
            if (Schema::hasColumn('absensi_setting', $kolom)) {
                Schema::table('absensi_setting', function (Blueprint $table) use ($kolom, $default): void {
                    $table->integer($kolom)->nullable()->default($default)->change();
                });
            }
        }
    }
};
