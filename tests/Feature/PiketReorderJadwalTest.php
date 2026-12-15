<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PiketReorderJadwalTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('piket_jadwal');
        Schema::dropIfExists('master_guru');
        Schema::dropIfExists('master_tp');
        Schema::dropIfExists('master_smt');
        Schema::dropIfExists('setting');
        Schema::dropIfExists('users_groups');
        Schema::dropIfExists('groups');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username')->nullable();
            $table->string('password')->nullable();
            $table->string('email')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->tinyInteger('active')->default(1);
            $table->string('remember_token')->nullable();
            $table->dateTime('remember_issued_at')->nullable();
        });

        Schema::create('groups', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('users_groups', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->integer('group_id');
        });

        Schema::create('master_tp', function (Blueprint $table) {
            $table->increments('id_tp');
            $table->string('tahun');
            $table->tinyInteger('active')->default(1);
        });

        Schema::create('master_smt', function (Blueprint $table) {
            $table->increments('id_smt');
            $table->string('smt');
            $table->tinyInteger('active')->default(1);
        });

        Schema::create('setting', function (Blueprint $table) {
            $table->increments('id_setting');
            $table->string('nama_sekolah')->nullable();
            $table->string('kepsek')->nullable();
            $table->string('nip')->nullable();
            $table->string('logo_kiri')->nullable();
        });

        Schema::create('master_guru', function (Blueprint $table) {
            $table->increments('id_guru');
            $table->integer('id_user')->nullable();
            $table->string('nama_guru');
            $table->string('nip')->nullable();
            $table->string('tgs_tambahan')->nullable();
        });

        Schema::create('piket_jadwal', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('id_tp');
            $table->integer('id_smt');
            $table->string('hari', 20);
            $table->integer('id_guru');
            $table->unsignedInteger('urutan')->default(0);
            $table->text('keterangan')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });

        DB::table('groups')->insert(['id' => 1, 'name' => 'admin']);
        DB::table('users')->insert([
            'id' => 1,
            'username' => 'admin',
            'password' => bcrypt('secret'),
            'active' => 1,
        ]);
        DB::table('users_groups')->insert(['user_id' => 1, 'group_id' => 1]);
        DB::table('master_tp')->insert(['id_tp' => 1, 'tahun' => '2026/2027', 'active' => 1]);
        DB::table('master_smt')->insert(['id_smt' => 1, 'smt' => 'Ganjil', 'active' => 1]);
        DB::table('setting')->insert(['id_setting' => 1, 'nama_sekolah' => 'SMA Uji']);

        DB::table('master_guru')->insert([
            ['id_guru' => 10, 'nama_guru' => 'Guru Satu', 'nip' => '1001'],
            ['id_guru' => 11, 'nama_guru' => 'Guru Dua', 'nip' => '1002'],
            ['id_guru' => 12, 'nama_guru' => 'Guru Tiga', 'nip' => '1003'],
        ]);

        $this->admin = User::findOrFail(1);
    }

    public function test_admin_can_reorder_and_move_piket_across_days(): void
    {
        $id1 = DB::table('piket_jadwal')->insertGetId([
            'id_tp' => 1, 'id_smt' => 1, 'hari' => 'Senin', 'id_guru' => 10, 'urutan' => 1,
        ]);
        $id2 = DB::table('piket_jadwal')->insertGetId([
            'id_tp' => 1, 'id_smt' => 1, 'hari' => 'Senin', 'id_guru' => 11, 'urutan' => 2,
        ]);
        $id3 = DB::table('piket_jadwal')->insertGetId([
            'id_tp' => 1, 'id_smt' => 1, 'hari' => 'Selasa', 'id_guru' => 12, 'urutan' => 1,
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson('/admin/piket/reorder-jadwal', [
                'orders' => [
                    'Senin' => [$id2],
                    'Selasa' => [$id1, $id3],
                ],
            ]);

        $response->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseHas('piket_jadwal', ['id' => $id2, 'hari' => 'Senin', 'urutan' => 1]);
        $this->assertDatabaseHas('piket_jadwal', ['id' => $id1, 'hari' => 'Selasa', 'urutan' => 1]);
        $this->assertDatabaseHas('piket_jadwal', ['id' => $id3, 'hari' => 'Selasa', 'urutan' => 2]);
    }

    public function test_admin_cannot_move_guru_to_day_where_already_scheduled(): void
    {
        $id1 = DB::table('piket_jadwal')->insertGetId([
            'id_tp' => 1, 'id_smt' => 1, 'hari' => 'Senin', 'id_guru' => 10, 'urutan' => 1,
        ]);
        $id2 = DB::table('piket_jadwal')->insertGetId([
            'id_tp' => 1, 'id_smt' => 1, 'hari' => 'Selasa', 'id_guru' => 10, 'urutan' => 1,
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson('/admin/piket/reorder-jadwal', [
                'orders' => [
                    'Senin' => [],
                    'Selasa' => [$id2, $id1],
                ],
            ]);

        $response->assertStatus(422)->assertJson(['status' => false]);

        // Pastikan posisi asli tidak berubah
        $this->assertDatabaseHas('piket_jadwal', ['id' => $id1, 'hari' => 'Senin', 'urutan' => 1]);
        $this->assertDatabaseHas('piket_jadwal', ['id' => $id2, 'hari' => 'Selasa', 'urutan' => 1]);
    }
}
