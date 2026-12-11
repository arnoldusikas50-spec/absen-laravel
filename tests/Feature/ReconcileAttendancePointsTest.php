<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReconcileAttendancePointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_fix_menulis_ulang_mutasi_harian_yang_tidak_sinkron(): void
    {
        $id = $this->buatAbsensi(['points' => 10]);
        DB::table('poin_history')->insert([
            'user_id' => 7,
            'poin' => 999,
            'tipe' => 'REWARD',
            'keterangan' => 'Poin Kehadiran Tgl 2026-01-12',
            'ref_id' => 'att-'.$id.'-daily',
            'created_at' => '2026-01-12 07:00:00',
        ]);

        // Read-only tidak mengubah apa pun.
        $this->artisan('attendance:reconcile-points')->assertExitCode(0);
        $this->assertSame(999, (int) DB::table('poin_history')->where('ref_id', 'att-'.$id.'-daily')->value('poin'));

        $this->artisan('attendance:reconcile-points', ['--fix' => true])->assertExitCode(0);

        $this->assertSame(
            10,
            (int) DB::table('poin_history')->where('ref_id', 'att-'.$id.'-daily')->value('poin')
        );
    }

    public function test_fix_menghapus_entri_lembur_ganda(): void
    {
        // points harian 35 sudah termasuk lembur 25; mutasi harian juga 35
        // (sync pernah jalan setelah lembur) DAN entri lembur terpisah 25
        // masih ada — saldo terhitung 60 sebelum perbaikan.
        $id = $this->buatAbsensi(['points' => 35]);
        DB::table('poin_history')->insert([
            'user_id' => 7,
            'poin' => 35,
            'tipe' => 'REWARD',
            'keterangan' => 'Poin Kehadiran Tgl 2026-01-12',
            'ref_id' => 'att-'.$id.'-daily',
            'created_at' => '2026-01-12 07:00:00',
        ]);
        DB::table('poin_history')->insert([
            'user_id' => 7,
            'poin' => 25,
            'tipe' => 'BONUS',
            'keterangan' => 'Lembur 2026-01-12 (5 jam)',
            'ref_id' => 'lembur-1',
            'created_at' => '2026-01-20 09:00:00',
        ]);
        DB::table('presensi_lembur')->insert([
            'id' => 1,
            'user_id' => 7,
            'tgl' => '2026-01-12',
            'total_jam' => 5,
            'status' => 'APPROVED',
            'created_at' => '2026-01-20 09:00:00',
            'updated_at' => '2026-01-20 09:00:00',
        ]);

        $this->artisan('attendance:reconcile-points', ['--fix' => true])->assertExitCode(0);

        $this->assertSame(35, (int) DB::table('poin_history')->where('user_id', 7)->sum('poin'));
        $this->assertSame(1, DB::table('poin_history')->where('user_id', 7)->count());
    }

    private function buatAbsensi(array $overrides = []): int
    {
        return (int) DB::table('absensi_harian')->insertGetId(array_merge([
            'user_id' => 7,
            'tgl' => '2026-01-12',
            'jam_masuk' => '2026-01-12 07:00:00',
            'jam_pulang' => '2026-01-12 15:00:00',
            'status_masuk' => 'ONTIME',
            'status_pulang' => 'ONTIME',
            'points' => 0,
            'denda' => 0,
            'created_at' => '2026-01-12 07:00:00',
            'updated_at' => '2026-01-12 15:00:00',
        ], $overrides));
    }

    private function createSchema(): void
    {
        Schema::create('absensi_harian', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->date('tgl');
            $table->dateTime('jam_masuk')->nullable();
            $table->dateTime('jam_pulang')->nullable();
            $table->string('status_masuk', 20)->nullable();
            $table->string('status_pulang', 20)->nullable();
            $table->integer('points')->default(0);
            $table->decimal('denda', 10, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('poin_history', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->integer('poin')->default(0);
            $table->string('tipe', 20)->nullable();
            $table->string('keterangan', 255)->nullable();
            $table->string('ref_id', 100)->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('presensi_lembur', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->date('tgl');
            $table->decimal('total_jam', 8, 2)->default(0);
            $table->string('status', 20)->default('PENDING');
            $table->timestamps();
        });
        Schema::create('absensi_pembayaran_denda', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('reward_redemption_id')->nullable();
            $table->integer('poin_digunakan')->default(0);
        });
        Schema::create('reward_redemptions', function ($table): void {
            $table->increments('id');
            $table->integer('poin_digunakan')->default(0);
        });
        Schema::create('absensi_setting', function ($table): void {
            $table->increments('id');
            $table->integer('denda_tier_1')->nullable();
            $table->integer('denda_tier_2')->nullable();
            $table->integer('denda_tier_3')->nullable();
            $table->integer('point_tier_1')->nullable();
            $table->integer('point_tier_2')->nullable();
            $table->integer('point_tier_3')->nullable();
            $table->integer('reward_point_tier_1')->nullable();
            $table->integer('reward_point_tier_2')->nullable();
            $table->integer('reward_point_tier_3')->nullable();
            $table->decimal('denda_per_point', 10, 2)->nullable();
            $table->decimal('max_denda_bulan', 10, 2)->nullable();
            $table->integer('denda_alpha_per_hari')->nullable();
            $table->integer('point_alpa')->nullable();
        });
    }
}
