<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Foreign key users_groups -> users/groups.
     *
     * Sengaja guarded dan bertahap:
     * - hanya MySQL/MariaDB (SQLite pada test tidak mendukung alter FK ini);
     * - FK yang sudah ada (mis. dari dump produksi) dilewati;
     * - bila masih ada baris orphan, log peringatan dan FK terkait dilewati
     *   supaya migration tidak gagal di tengah deploy. Bersihkan orphan lalu
     *   jalankan ulang logika ini secara manual bila ingin FK aktif penuh.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        if (! Schema::hasTable('users_groups') || ! Schema::hasTable('users') || ! Schema::hasTable('groups')) {
            return;
        }

        $existing = collect(Schema::getForeignKeys('users_groups'))
            ->pluck('name')
            ->all();

        $orphanUsers = (int) DB::table('users_groups')
            ->leftJoin('users', 'users.id', '=', 'users_groups.user_id')
            ->whereNull('users.id')
            ->count();

        if ($orphanUsers > 0) {
            Log::warning("[migration fk users_groups] {$orphanUsers} baris orphan user_id dilewati (FK fk_ug_user). Bersihkan data orphan lalu tambahkan FK secara manual.");
        } elseif (! in_array('fk_ug_user', $existing, true)) {
            Schema::table('users_groups', function (Blueprint $table): void {
                $table->foreign('user_id', 'fk_ug_user')
                    ->references('id')->on('users')
                    ->cascadeOnDelete();
            });
        }

        $orphanGroups = (int) DB::table('users_groups')
            ->leftJoin('groups', 'groups.id', '=', 'users_groups.group_id')
            ->whereNull('groups.id')
            ->count();

        if ($orphanGroups > 0) {
            Log::warning("[migration fk users_groups] {$orphanGroups} baris orphan group_id dilewati (FK fk_ug_group). Bersihkan data orphan lalu tambahkan FK secara manual.");
        } elseif (! in_array('fk_ug_group', $existing, true)) {
            Schema::table('users_groups', function (Blueprint $table): void {
                $table->foreign('group_id', 'fk_ug_group')
                    ->references('id')->on('groups')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasTable('users_groups')) {
            return;
        }

        $existing = collect(Schema::getForeignKeys('users_groups'))
            ->pluck('name')
            ->all();

        Schema::table('users_groups', function (Blueprint $table) use ($existing): void {
            if (in_array('fk_ug_user', $existing, true)) {
                $table->dropForeign('fk_ug_user');
            }
            if (in_array('fk_ug_group', $existing, true)) {
                $table->dropForeign('fk_ug_group');
            }
        });
    }
};
