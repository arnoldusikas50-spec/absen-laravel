<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flag "wajib ganti password pada login pertama" untuk akun yang dibuat
 * atau di-reset admin dengan kredensial awal yang diketahui luas
 * (guru 123456, siswa NISN). Middleware RevalidateAuthenticatedUser
 * mengarahkan pengguna berflag ini ke halaman ganti password sampai
 * mereka menetapkan password sendiri (min. 8 karakter) — flag hanya
 * diset pada jalur pembuatan/reset admin, bukan untuk akun yang sudah
 * ada (default 0 agar tidak mengunci pengguna eksisting).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'must_change_password')) {
                $table->dropColumn('must_change_password');
            }
        });
    }
};
