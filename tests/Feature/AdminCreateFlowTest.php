<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regresi alur tambah data admin.
 *
 * Dua bug produksi sebelumnya lolos karena kolom NOT NULL tanpa default
 * (master_siswa.nik/warga_negara, users.ip_address/created_on) tidak diisi.
 * Test ini memakai skema yang memuat kolom wajib tersebut, jadi insert yang
 * lupa mengisinya akan gagal seperti di MySQL produksi.
 */
class AdminCreateFlowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * User admin dengan grup "admin" agar middleware role meloloskan request.
     */
    private function admin(): User
    {
        $groupId = (int) DB::table('groups')->insertGetId([
            'name' => 'admin',
            'description' => '',
        ]);

        $user = User::factory()->create();
        DB::table('users_groups')->insert([
            'user_id' => $user->id,
            'group_id' => $groupId,
        ]);

        return $user;
    }

    /**
     * SQLite tidak memberi AUTO_INCREMENT pada PK komposit master_siswa,
     * sedangkan MySQL produksi memberikannya. Tabel diganti versi ringkas
     * dengan id_siswa auto-increment, tetapi kolom NOT NULL tanpa default
     * (nik, warga_negara) tetap dipertahankan seperti produksi.
     */
    private function siapkanMasterSiswaUji(): void
    {
        Schema::drop('master_siswa');

        Schema::create('master_siswa', function (Blueprint $table): void {
            $table->increments('id_siswa');
            $table->string('nisn', 50);
            $table->string('nis', 20);
            $table->string('nama', 50);
            $table->string('jenis_kelamin', 1)->nullable();
            $table->string('username', 50);
            $table->integer('kelas_awal')->nullable();
            $table->string('tahun_masuk', 30)->nullable();
            $table->string('agama', 10)->nullable();
            $table->string('foto', 255)->nullable()->default('siswa.png');
            $table->string('nik', 30);
            $table->string('warga_negara', 20);
            $table->string('uid', 255)->unique();
        });
    }

    public function test_tambah_siswa_baru_mengisi_kolom_wajib_dan_membuat_akun(): void
    {
        $this->siapkanMasterSiswaUji();

        $response = $this->actingAs($this->admin())->post('datasiswa/create', [
            'nama_siswa' => 'Budi Santoso',
            'nis' => '24010001',
            'nisn' => '0099887766',
            'username' => 'budisiswa',
            'password' => 'rahasia123',
            'jenis_kelamin' => 'L',
            'agama' => 'Islam',
            'kelas_awal' => '10',
            'tahun_masuk' => '2026-07-01',
        ]);

        $response->assertOk()->assertJson(['insert' => true]);

        $this->assertDatabaseHas('master_siswa', [
            'nis' => '24010001',
            'nama' => 'BUDI SANTOSO',
            'nik' => '0',
            'warga_negara' => 'Indonesia',
            'kelas_awal' => 10,
        ]);

        $siswa = DB::table('master_siswa')->where('nis', '24010001')->first();
        $this->assertNotNull($siswa);
        $this->assertNotEmpty($siswa->uid);

        $this->assertDatabaseHas('buku_induk', ['id_siswa' => $siswa->id_siswa]);

        $akun = DB::table('users')->where('username', 'budisiswa')->first();
        $this->assertNotNull($akun, 'Akun login siswa harus dibuat.');
        $this->assertNotNull($akun->created_on);
        $this->assertDatabaseHas('users_groups', [
            'user_id' => $akun->id,
            'group_id' => 3,
        ]);
    }

    public function test_tambah_guru_baru_mengisi_kolom_wajib_dan_membuat_akun(): void
    {
        $response = $this->actingAs($this->admin())->post('dataguru/create', [
            'nama_guru' => 'Siti Aminah',
            'nip' => '1987654321',
            'kode_guru' => 'SA',
            'username' => 'siti.guru',
            'password' => 'rahasia123',
        ]);

        $response->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseHas('master_guru', [
            'nip' => '1987654321',
            'nama_guru' => 'SITI AMINAH',
            'username' => 'siti.guru',
        ]);

        $akun = DB::table('users')->where('username', 'siti.guru')->first();
        $this->assertNotNull($akun, 'Akun login guru harus dibuat.');
        $this->assertNotNull($akun->created_on);
        $this->assertSame('127.0.0.1', $akun->ip_address);
        $this->assertDatabaseHas('users_groups', [
            'user_id' => $akun->id,
            'group_id' => 2,
        ]);
    }

    public function test_tambah_anggota_osis_menyimpan_anggota_pada_periode(): void
    {
        DB::table('master_siswa')->insert([
            'id_siswa' => 10,
            'nisn' => '0011223344',
            'nis' => '24010010',
            'nama' => 'DEWI LESTARI',
            'jenis_kelamin' => 'P',
            'username' => 'dewi.siswa',
            'nik' => '0',
            'warga_negara' => 'Indonesia',
            'uid' => 'uji-osis-10',
        ]);

        $response = $this->actingAs($this->admin())->post('admin/osis/anggota', [
            'id_siswa' => 10,
            'id_jabatan' => 0,
            'id_periode' => 0,
            'status' => 'aktif',
            'nama_tampilan' => 'Ketua OSIS',
        ]);

        $response->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseHas('osis_anggota', [
            'id_siswa' => 10,
            'status' => 'aktif',
            'nama_tampilan' => 'Ketua OSIS',
        ]);
    }
}
