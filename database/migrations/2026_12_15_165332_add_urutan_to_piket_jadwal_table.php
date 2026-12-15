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
        if (Schema::hasTable('piket_jadwal') && ! Schema::hasColumn('piket_jadwal', 'urutan')) {
            Schema::table('piket_jadwal', function (Blueprint $table) {
                $table->unsignedInteger('urutan')->default(0)->after('id_guru');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('piket_jadwal') && Schema::hasColumn('piket_jadwal', 'urutan')) {
            Schema::table('piket_jadwal', function (Blueprint $table) {
                $table->dropColumn('urutan');
            });
        }
    }
};
