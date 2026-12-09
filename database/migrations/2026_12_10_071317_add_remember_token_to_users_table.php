<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom remember-me bawaan Laravel:
 *   - remember_token      : token recaller (dirotasi guard saat login ulang).
 *   - remember_issued_at  : unix timestamp penerbitan, dipakai middleware untuk
 *                           menegakkan kebijakan "tetap login" maksimal 30 hari.
 *
 * remember_selector/remember_code warisan RememberLogin kustom dibiarkan apa
 * adanya; tidak lagi ditulis setelah migrasi ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'remember_token')) {
                $table->string('remember_token', 100)->nullable()->after('remember_code');
            }
            if (! Schema::hasColumn('users', 'remember_issued_at')) {
                $table->unsignedInteger('remember_issued_at')->nullable()->after('remember_token');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['remember_issued_at', 'remember_token'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
