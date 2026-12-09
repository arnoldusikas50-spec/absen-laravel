<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom kustomisasi kartu per anggota OSIS:
 * - nama_tampilan: nama yang dicetak pada kartu (kosong = nama asli siswa)
 * - foto_profil: foto khusus kartu OSIS di uploads/osis_profil/
 *   (kosong = memakai foto profil siswa dari master_siswa)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('osis_anggota')) {
            return;
        }

        Schema::table('osis_anggota', function (Blueprint $table) {
            if (! Schema::hasColumn('osis_anggota', 'nama_tampilan')) {
                $table->string('nama_tampilan', 100)->nullable()->after('catatan');
            }
            if (! Schema::hasColumn('osis_anggota', 'foto_profil')) {
                $table->string('foto_profil', 255)->nullable()->after('nama_tampilan');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('osis_anggota')) {
            return;
        }

        Schema::table('osis_anggota', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('osis_anggota', 'foto_profil')) {
                $columns[] = 'foto_profil';
            }
            if (Schema::hasColumn('osis_anggota', 'nama_tampilan')) {
                $columns[] = 'nama_tampilan';
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
