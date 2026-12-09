<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceForeignKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_is_safe_noop_on_sqlite_and_preserves_data(): void
    {
        DB::table('level_kelas')->insert(['id_level' => 1, 'level' => 10]);
        $kelasId = (int) DB::table('master_kelas')->insertGetId([
            'id_tp' => 1, 'id_smt' => 1, 'nama_kelas' => 'X Uji', 'level_id' => 1,
        ]);
        $userId = (int) User::factory()->create()->getKey();
        DB::table('absensi_harian')->insert([
            'user_id' => $userId, 'tgl' => '2026-01-15', 'status_masuk' => 'ONTIME',
        ]);
        DB::table('presensi_siswa')->insert([
            'id_kelas' => $kelasId, 'id_siswa' => 999, 'tgl' => '2026-01-15', 'status' => 'HADIR',
        ]);

        // Di SQLite migration harus no-op tanpa error dan tanpa mengubah data.
        // Di MySQL jalur yang sama menerapkan FK yang lolos audit orphan.
        $migration = require database_path('migrations/2026_12_10_070925_add_foreign_keys_to_attendance_tables.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('absensi_harian')->where('user_id', $userId)->count());
        $this->assertSame(1, DB::table('presensi_siswa')->where('id_kelas', $kelasId)->count());

        $migration->down();

        $this->assertSame(1, DB::table('absensi_harian')->where('user_id', $userId)->count());
    }
}
