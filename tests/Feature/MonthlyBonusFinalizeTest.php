<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MonthlyBonusFinalizeTest extends TestCase
{
    private int $guruId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();

        $this->guruId = (int) DB::table('users')->insertGetId([
            'username' => 'guru-uji',
            'password' => 'x',
            'active' => 1,
            'first_name' => 'Guru',
            'last_name' => 'Uji',
            'created_on' => time(),
            'last_login' => time(),
        ]);
        DB::table('users_groups')->insert(['user_id' => $this->guruId, 'group_id' => 2]);

        // Tiga hari ONTIME penuh pada Januari 2026: skor 3 x 10 = 30.
        foreach (['2026-01-12', '2026-01-13', '2026-01-14'] as $tgl) {
            DB::table('absensi_harian')->insert([
                'user_id' => $this->guruId,
                'tgl' => $tgl,
                'jam_masuk' => $tgl.' 07:00:00',
                'jam_pulang' => $tgl.' 15:00:00',
                'status_masuk' => 'ONTIME',
                'status_pulang' => 'ONTIME',
                'telat_menit' => 0,
                'datang_awal_menit' => 0,
                'pulang_cepat_menit' => 0,
                'pulang_akhir_menit' => 0,
                'points' => 0,
                'denda' => 0,
                'created_at' => $tgl.' 15:00:00',
                'updated_at' => $tgl.' 15:00:00',
            ]);
        }
    }

    public function test_finalize_menulis_bonus_bulan_lengkap_dan_idempoten(): void
    {
        $this->artisan('points:finalize-monthly-bonus', ['--bulan' => 1, '--tahun' => 2026])
            ->assertExitCode(0);

        $entry = DB::table('poin_history')
            ->where('user_id', $this->guruId)
            ->where('ref_id', 'bonus-score-2026-01')
            ->first();

        $this->assertNotNull($entry);
        $this->assertSame(30, (int) $entry->poin);
        // Atribusi mengikuti bulan bonus, bukan tanggal jalan command.
        $this->assertSame('2026-01-31 23:59:59', (string) $entry->created_at);

        // Jalan kedua untuk bulan yang sama tidak menulis ganda.
        $this->artisan('points:finalize-monthly-bonus', ['--bulan' => 1, '--tahun' => 2026])
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('poin_history')
            ->where('user_id', $this->guruId)
            ->where('ref_id', 'bonus-score-2026-01')
            ->count());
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
        Schema::create('users_groups', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('group_id');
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
