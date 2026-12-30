<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IzinPulangAwalTest extends TestCase
{
    private int $adminId;

    private int $guruId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        $this->adminId = $this->createUser('admin', 'Admin Uji');
        $this->guruId = $this->createUser('guru', 'Guru Uji');

        DB::table('absensi_setting')->insert([
            'denda_tier_1' => 100,
            'denda_tier_2' => 200,
            'denda_tier_3' => 500,
            'point_tier_1' => 1,
            'point_tier_2' => 2,
            'point_tier_3' => 5,
            'max_denda_bulan' => 0,
        ]);
    }

    public function test_approve_membebaskan_penalti_pulang_awal_yang_ditahan(): void
    {
        $id = $this->buatBarisPending();

        $response = $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.izin-pulang.approve', $id));

        $response->assertOk()->assertJson(['status' => true]);

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        $this->assertSame('approved', $row->izin_pulang_status);
        $this->assertNotNull($row->izin_pulang_decided_at);
        // Poin & denda tidak berubah — denda pulang awal memang tidak
        // pernah dicatat selama status 'pending'.
        $this->assertSame(2, (int) $row->points);
        $this->assertSame(5000.0, (float) $row->denda);
        $this->assertSame('EARLY', $row->status_pulang);
    }

    public function test_reject_menerapkan_denda_dan_poin_pulang_awal(): void
    {
        $id = $this->buatBarisPending();

        $response = $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.izin-pulang.reject', $id), [
                'alasan' => 'Tidak ada bukti sakit',
            ]);

        $response->assertOk()->assertJson(['status' => true]);

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        $this->assertSame('rejected', $row->izin_pulang_status);
        // 30 menit pulang cepat @ tier1: 30 x Rp100 = Rp3.000, 30 x 1 poin.
        $this->assertSame(8000.0, (float) $row->denda);
        $this->assertSame(-28, (int) $row->points);
        $this->assertStringContainsString('Pulang Awal 30 menit', (string) $row->keterangan_denda);
        $this->assertStringContainsString('ditolak', (string) $row->keterangan_denda);
    }

    public function test_keputusan_hanya_bisa_satu_kali(): void
    {
        $id = $this->buatBarisPending();
        $admin = User::find($this->adminId);

        $this->actingAs($admin)
            ->postJson(route('admin.presensi.izin-pulang.approve', $id))
            ->assertOk()->assertJson(['status' => true]);

        $this->actingAs($admin)
            ->postJson(route('admin.presensi.izin-pulang.reject', $id))
            ->assertOk()->assertJson(['status' => false]);

        $this->actingAs($admin)
            ->postJson(route('admin.presensi.izin-pulang.approve', $id))
            ->assertOk()->assertJson(['status' => false]);
    }

    public function test_klaim_pending_pada_baris_bukan_pulang_tercatat_ditolak(): void
    {
        $id = $this->buatBarisPending(['status_pulang' => 'ONTIME', 'pulang_cepat_menit' => 0]);

        $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.izin-pulang.approve', $id))
            ->assertOk()->assertJson(['status' => false]);

        $this->assertSame('pending', DB::table('absensi_harian')->where('id', $id)->value('izin_pulang_status'));
    }

    public function test_hitung_ulang_membersihkan_klaim_pending_yang_bukan_pulang_awal(): void
    {
        // jam_pulang 16:00 sudah lewat batas 15:00 — baris bukan pulang awal,
        // jadi klaim izin pending tidak relevan dan harus dibersihkan.
        $id = $this->buatBarisPending([
            'jam_pulang' => '2026-01-15 16:00:00',
        ]);

        $response = $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.recalculate-day.recalculate_day_attendance'), [
                'date' => '2026-01-15',
            ])
            ->assertOk()->assertJson(['status' => true]);

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        $this->assertSame('ONTIME', $row->status_pulang);
        $this->assertNull($row->izin_pulang_status);
        $this->assertNull($row->izin_pulang_keterangan);
    }

    public function test_hitung_ulang_mempertahankan_klaim_pending_dan_penalti_saat_masih_pulang_awal(): void
    {
        // jam_pulang 14:00 tetap 60 menit sebelum batas — klaim pending
        // dipertahankan dan denda/poin pulang awal tetap ditahan.
        // jam_masuk 08:00 (batas 07:30, grace 15) → telat 15 menit = Rp1.500.
        $id = $this->buatBarisPending([
            'jam_masuk' => '2026-01-15 08:00:00',
            'jam_pulang' => '2026-01-15 14:00:00',
            'pulang_cepat_menit' => 60,
        ]);

        $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.recalculate-day.recalculate_day_attendance'), [
                'date' => '2026-01-15',
            ])
            ->assertOk()->assertJson(['status' => true]);

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        $this->assertSame('EARLY', $row->status_pulang);
        $this->assertSame('pending', $row->izin_pulang_status);
        // Hanya porsi telat masuk yang dihitung; porsi pulang awal ditahan.
        $this->assertSame(1500.0, (float) $row->denda);
        $this->assertStringNotContainsString('Pulang Awal', (string) $row->keterangan_denda);
    }

    public function test_reject_dengan_alasan_terlalu_panjang_ditolak_form_request(): void
    {
        $id = $this->buatBarisPending();

        $response = $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.izin-pulang.reject', $id), [
                'alasan' => str_repeat('a', 501),
            ]);

        $response->assertStatus(422)->assertJson(['status' => false]);
        $this->assertSame('pending', DB::table('absensi_harian')->where('id', $id)->value('izin_pulang_status'));
    }

    public function test_hitung_ulang_menyinkronkan_poin_ke_ledger(): void
    {
        // Points tersimpan sengaja dibuat basi (999); hitung ulang menimpa
        // absensi_harian.points DAN harus menulis ulang mutasi harian di
        // poin_history agar saldo guru tidak basi.
        $id = $this->buatBarisPending([
            'points' => 999,
            'jam_pulang' => '2026-01-15 16:00:00',
            'izin_pulang_status' => null,
            'izin_pulang_keterangan' => null,
        ]);

        $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.recalculate-day.recalculate_day_attendance'), [
                'date' => '2026-01-15',
            ])
            ->assertOk()->assertJson(['status' => true]);

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        $this->assertNotSame(999, (int) $row->points);

        $ledger = DB::table('poin_history')->where('ref_id', 'att-'.$id.'-daily')->first();
        $this->assertNotNull($ledger);
        $this->assertSame((int) $row->points, (int) $ledger->poin);
    }

    public function test_guru_tidak_bisa_memproses_izin_pulang_awal(): void
    {
        $id = $this->buatBarisPending();

        $this->actingAs(User::find($this->guruId))
            ->postJson(route('admin.presensi.izin-pulang.approve', $id))
            ->assertForbidden();

        $this->assertSame('pending', DB::table('absensi_harian')->where('id', $id)->value('izin_pulang_status'));
    }

    private function buatBarisPending(array $overrides = []): int
    {
        return (int) DB::table('absensi_harian')->insertGetId(array_merge([
            'user_id' => $this->guruId,
            'tgl' => '2026-01-15',
            'jam_masuk' => '2026-01-15 07:00:00',
            'jam_pulang' => '2026-01-15 11:30:00',
            'status_masuk' => 'ONTIME',
            'status_pulang' => 'EARLY',
            'pulang_cepat_menit' => 30,
            'points' => 2,
            'denda' => 5000,
            'keterangan_denda' => 'Telat 10 menit (Progresif)',
            'poin_penalti_pulang' => 0,
            'pulang_tidak_tercatat' => 0,
            'izin_pulang_status' => 'pending',
            'izin_pulang_keterangan' => 'Sakit perut',
            'created_at' => '2026-01-15 11:30:00',
            'updated_at' => '2026-01-15 11:30:00',
        ], $overrides));
    }

    private function createUser(string $roleName, string $nama): int
    {
        $id = (int) DB::table('users')->insertGetId([
            'username' => strtolower($roleName).'-'.uniqid(),
            'password' => 'x',
            'active' => 1,
            'first_name' => $nama,
            'last_name' => '',
            'created_on' => time(),
            'last_login' => time(),
        ]);

        $groupId = (int) DB::table('groups')->insertGetId(['name' => $roleName]);
        DB::table('users_groups')->insert(['user_id' => $id, 'group_id' => $groupId]);

        return $id;
    }

    private function createSchema(): void
    {
        Schema::create('users', function ($table): void {
            $table->increments('id');
            $table->string('username')->nullable();
            $table->string('password')->nullable();
            $table->integer('active')->default(1);
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->integer('created_on')->nullable();
            $table->integer('last_login')->nullable();
        });
        Schema::create('groups', function ($table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('users_groups', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('group_id');
        });
        Schema::create('absensi_setting', function ($table): void {
            $table->increments('id');
            $table->integer('denda_tier_1')->nullable();
            $table->integer('denda_tier_2')->nullable();
            $table->integer('denda_tier_3')->nullable();
            $table->integer('point_tier_1')->nullable();
            $table->integer('point_tier_2')->nullable();
            $table->integer('point_tier_3')->nullable();
            $table->decimal('max_denda_bulan', 12, 2)->nullable();
        });
        Schema::create('absensi_harian', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->date('tgl');
            $table->dateTime('jam_masuk')->nullable();
            $table->dateTime('jam_pulang')->nullable();
            $table->string('status_masuk', 20)->nullable();
            $table->string('status_pulang', 20)->nullable();
            $table->integer('telat_menit')->default(0);
            $table->integer('datang_awal_menit')->default(0);
            $table->integer('pulang_cepat_menit')->default(0);
            $table->integer('pulang_akhir_menit')->default(0);
            $table->integer('points')->default(0);
            $table->decimal('denda', 10, 2)->default(0);
            $table->text('keterangan')->nullable();
            $table->text('keterangan_denda')->nullable();
            $table->integer('poin_penalti_pulang')->default(0);
            $table->boolean('pulang_tidak_tercatat')->default(false);
            $table->string('izin_pulang_status', 20)->nullable();
            $table->text('izin_pulang_keterangan')->nullable();
            $table->dateTime('izin_pulang_decided_at')->nullable();
            $table->timestamps();
        });
        Schema::create('poin_history', function ($table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id');
            $table->integer('poin')->default(0);
            $table->string('tipe', 20)->nullable();
            $table->string('keterangan', 255)->nullable();
            $table->string('ref_id', 100)->nullable();
            $table->dateTime('created_at')->nullable();
        });
    }
}
