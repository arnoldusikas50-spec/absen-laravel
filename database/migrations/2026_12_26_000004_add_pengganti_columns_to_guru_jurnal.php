<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dukungan guru pengganti (inval) pada `guru_jurnal`:
 * memungkinkan guru pengganti mengisi jurnal untuk slot guru lain
 * dan otomatis memenuhi kewajiban jurnal guru yang digantikan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('guru_jurnal')) {
            return;
        }

        if (! Schema::hasColumn('guru_jurnal', 'is_pengganti')) {
            Schema::table('guru_jurnal', function (Blueprint $table) {
                $table->boolean('is_pengganti')->default(false);
            });
        }

        if (! Schema::hasColumn('guru_jurnal', 'id_guru_asli')) {
            Schema::table('guru_jurnal', function (Blueprint $table) {
                $table->integer('id_guru_asli')->nullable();
                $table->index(['id_guru_asli', 'tanggal'], 'guru_jurnal_guru_asli_tanggal_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('guru_jurnal')) {
            return;
        }

        if (Schema::hasColumn('guru_jurnal', 'id_guru_asli')) {
            Schema::table('guru_jurnal', function (Blueprint $table) {
                $table->dropIndex('guru_jurnal_guru_asli_tanggal_index');
                $table->dropColumn('id_guru_asli');
            });
        }

        if (Schema::hasColumn('guru_jurnal', 'is_pengganti')) {
            Schema::table('guru_jurnal', function (Blueprint $table) {
                $table->dropColumn('is_pengganti');
            });
        }
    }
};
