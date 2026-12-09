<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConvertSerializedColumnsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_serialized_values_are_converted_to_json_and_json_values_untouched(): void
    {
        $mapel = [['id_mapel' => 1, 'nama_mapel' => 'Matematika', 'kelas_mapel' => [['kelas' => 2]]]];

        DB::table('jabatan_guru')->insert([
            'id_jabatan_guru' => 'test-serialized',
            'id_guru' => 1,
            'id_jabatan' => 1,
            'id_tp' => 1,
            'id_smt' => 1,
            'mapel_kelas' => serialize($mapel),
            'ekstra_kelas' => 'b:0;',
        ]);
        DB::table('jabatan_guru')->insert([
            'id_jabatan_guru' => 'test-json',
            'id_guru' => 2,
            'id_jabatan' => 1,
            'id_tp' => 1,
            'id_smt' => 1,
            'mapel_kelas' => json_encode($mapel),
            'ekstra_kelas' => null,
        ]);

        DB::table('level_kelas')->insert(['id_level' => 1, 'level' => 10]);
        DB::table('master_kelas')->insert([
            'id_tp' => 1,
            'id_smt' => 1,
            'nama_kelas' => 'X Uji',
            'level_id' => 1,
            'jumlah_siswa' => serialize([11, 12]),
        ]);

        // Migration sudah berjalan saat RefreshDatabase (tabel kosong saat
        // itu). Jalankan up() sekali lagi untuk baris yang baru dibuat:
        // harus idempotent terhadap nilai JSON dan mengonversi serialize.
        $migration = require database_path('migrations/2026_12_10_061610_convert_serialized_assignment_columns_to_json.php');
        $migration->up();

        $serializedRow = DB::table('jabatan_guru')->where('id_jabatan_guru', 'test-serialized')->first();
        $this->assertSame($mapel, json_decode((string) $serializedRow->mapel_kelas, true));
        $this->assertSame('[]', $serializedRow->ekstra_kelas);

        $jsonRow = DB::table('jabatan_guru')->where('id_jabatan_guru', 'test-json')->first();
        $this->assertSame(json_encode($mapel), $jsonRow->mapel_kelas);
        $this->assertNull($jsonRow->ekstra_kelas);

        $kelas = DB::table('master_kelas')->where('nama_kelas', 'X Uji')->first();
        $this->assertSame([11, 12], json_decode((string) $kelas->jumlah_siswa, true));
    }
}
