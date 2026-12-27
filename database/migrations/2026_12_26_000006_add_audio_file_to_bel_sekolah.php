<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upgrade modul Bel Sekolah Otomatis:
 * - audio_path: file MP3/WAV/OGG rekaman kustom (pengumuman suara asli, aman tanpa TTS browser)
 * - volume: level volume per jadwal bel (10-100)
 * - keterangan: catatan operasional tambahan
 * - last_rung_at: waktu presisi terakhir kali berbunyi
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bel_sekolah')) {
            return;
        }

        if (! Schema::hasColumn('bel_sekolah', 'audio_path')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->string('audio_path', 255)->nullable();
            });
        }
        if (! Schema::hasColumn('bel_sekolah', 'volume')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->unsignedTinyInteger('volume')->default(85);
            });
        }
        if (! Schema::hasColumn('bel_sekolah', 'keterangan')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->string('keterangan', 255)->nullable();
            });
        }
        if (! Schema::hasColumn('bel_sekolah', 'last_rung_at')) {
            Schema::table('bel_sekolah', function (Blueprint $table) {
                $table->dateTime('last_rung_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('bel_sekolah')) {
            return;
        }

        $drop = [];
        foreach (['audio_path', 'volume', 'keterangan', 'last_rung_at'] as $col) {
            if (Schema::hasColumn('bel_sekolah', $col)) {
                $drop[] = $col;
            }
        }
        if (! empty($drop)) {
            Schema::table('bel_sekolah', function (Blueprint $table) use ($drop) {
                $table->dropColumn($drop);
            });
        }
    }
};
