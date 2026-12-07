<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('level_guru')) {
            return;
        }

        $exists = DB::table('level_guru')
            ->whereRaw('LOWER(level) LIKE ?', ['%tenaga kependidikan%'])
            ->orWhereRaw('LOWER(level) LIKE ?', ['%pegawai%'])
            ->exists();

        if (! $exists) {
            DB::table('level_guru')->insert([
                'level' => 'Pegawai / Tenaga Kependidikan',
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('level_guru')) {
            return;
        }

        DB::table('level_guru')
            ->where('level', 'Pegawai / Tenaga Kependidikan')
            ->delete();
    }
};
