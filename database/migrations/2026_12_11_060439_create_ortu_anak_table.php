<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tautan akun orang tua (users grup 'ortu') ke anak-anaknya (master_siswa).
 * Portal orang tua hanya boleh membaca/mengajukan izin untuk id_siswa
 * yang tertaut di sini — tidak ada akses berdasarkan tebakan ID.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ortu_anak')) {
            Schema::create('ortu_anak', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('user_id');
                $table->integer('id_siswa');
                $table->string('hubungan', 30)->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'id_siswa']);
                $table->index('id_siswa');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ortu_anak');
    }
};
