<?php

namespace Tests\Feature;

use App\Services\AttendanceRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AttendanceRecorderTest extends TestCase
{
    private object $setting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        DB::table('users')->insert(['id' => 7, 'username' => 'guru-uji', 'active' => 1]);

        $this->setting = (object) [
            'jam_masuk' => '07:00:00',
            'jam_pulang' => '15:00:00',
            'grace_period' => 0,
            'denda_tier_1' => 100,
            'denda_tier_2' => 200,
            'denda_tier_3' => 500,
            'point_tier_1' => 1,
            'point_tier_2' => 2,
            'point_tier_3' => 5,
            'reward_cap_menit' => 30,
            'reward_point_tier_1' => 1,
            'reward_point_tier_2' => 1,
            'reward_point_tier_3' => 2,
            'max_denda_bulan' => 0,
        ];
    }

    public function test_compute_checkin_telat_dan_datang_awal(): void
    {
        $recorder = new AttendanceRecorder;
        $jadwal = ['jam_masuk' => '07:00:00', 'grace_menit' => 0];

        $telat = $recorder->computeCheckin(7, '2026-01-12', '2026-01-12 07:45:00', $this->setting, $jadwal);
        $this->assertSame('LATE', $telat['status_masuk']);
        $this->assertSame(45, $telat['telat_menit']);
        $this->assertSame(-60, $telat['points']);
        $this->assertSame(6000.0, $telat['denda']);

        $awal = $recorder->computeCheckin(7, '2026-01-12', '2026-01-12 06:30:00', $this->setting, $jadwal);
        $this->assertSame('ONTIME', $awal['status_masuk']);
        $this->assertSame(30, $awal['datang_awal_menit']);
        $this->assertSame(30, $awal['points']);
        $this->assertSame(0.0, $awal['denda']);
    }

    public function test_compute_checkout_proteksi_dinas_wfh_dan_klaim_izin(): void
    {
        $recorder = new AttendanceRecorder;

        $dinas = $recorder->computeCheckout(
            (object) ['user_id' => 7, 'status_masuk' => 'DINAS_APPROVED', 'status_pulang' => null, 'points' => 10, 'denda' => 0],
            '2026-01-12',
            '14:30:00',
            $this->setting,
            '15:00:00'
        );
        $this->assertSame('DINAS_APPROVED', $dinas['status_pulang']);
        $this->assertSame(0, $dinas['pulang_cepat_menit']);
        $this->assertSame(0, $dinas['points_delta']);

        $wfh = $recorder->computeCheckout(
            (object) ['user_id' => 7, 'status_masuk' => 'WFH', 'status_pulang' => null, 'points' => 0, 'denda' => 0],
            '2026-01-12',
            '14:30:00',
            $this->setting,
            '15:00:00'
        );
        $this->assertSame('WFH', $wfh['status_pulang']);
        $this->assertSame(30, $wfh['pulang_cepat_menit']);
        $this->assertSame(0, $wfh['points_delta']);
        $this->assertSame(0.0, $wfh['denda_delta']);

        $klaim = $recorder->computeCheckout(
            (object) ['user_id' => 7, 'status_masuk' => 'ONTIME', 'status_pulang' => null, 'points' => 0, 'denda' => 0],
            '2026-01-12',
            '14:30:00',
            $this->setting,
            '15:00:00',
            true
        );
        $this->assertTrue($klaim['izin_pulang_pending']);
        $this->assertSame(0, $klaim['points_delta']);
    }

    public function test_record_checkin_menerapkan_cap_tapi_poin_tidak_tercap(): void
    {
        $this->setting->max_denda_bulan = 1000;

        $recorded = (new AttendanceRecorder)->recordCheckin([
            'user_id' => 7,
            'id_guru' => 1,
            'tgl' => '2026-01-12',
            'jam_masuk' => '2026-01-12 07:45:00',
            'status_masuk' => 'LATE',
            'telat_menit' => 45,
            'datang_awal_menit' => 0,
            'points' => -60,
            'denda' => 6000,
            'keterangan_denda' => 'Telat Masuk 45 menit (Progresif)',
            'setting' => $this->setting,
        ]);

        $this->assertTrue($recorded['capped']);
        $this->assertSame(1000.0, $recorded['denda']);

        $row = DB::table('absensi_harian')->where('id', $recorded['id'])->first();
        $this->assertSame(-60, (int) $row->points);
        $this->assertSame(1000.0, (float) $row->denda);

        $this->assertSame(-60, (int) DB::table('poin_history')
            ->where('ref_id', 'att-'.$recorded['id'].'-daily')
            ->value('poin'));
    }

    public function test_record_checkout_idempoten(): void
    {
        $id = (int) DB::table('absensi_harian')->insertGetId([
            'user_id' => 7,
            'tgl' => '2026-01-12',
            'jam_masuk' => '2026-01-12 07:00:00',
            'status_masuk' => 'ONTIME',
            'points' => 0,
            'denda' => 0,
            'created_at' => '2026-01-12 07:00:00',
            'updated_at' => '2026-01-12 07:00:00',
        ]);

        $existing = DB::table('absensi_harian')->where('id', $id)->first();
        $recorder = new AttendanceRecorder;

        $pertama = $recorder->recordCheckout([
            'existing' => $existing,
            'user_id' => 7,
            'tgl' => '2026-01-12',
            'jam' => '14:30:00',
            'jam_pulang' => '2026-01-12 14:30:00',
            'setting' => $this->setting,
            'jam_pulang_limit' => '15:00:00',
        ]);
        $this->assertTrue($pertama['ok']);
        $this->assertSame(-30, $pertama['points']);
        $this->assertSame(3000.0, $pertama['denda']);

        // Objek existing yang sama (belum dimuat ulang) & jam_pulang sudah
        // terisi di DB: tulis kedua harus ditolak tanpa menggandakan poin.
        $kedua = $recorder->recordCheckout([
            'existing' => $existing,
            'user_id' => 7,
            'tgl' => '2026-01-12',
            'jam' => '14:30:00',
            'jam_pulang' => '2026-01-12 14:30:00',
            'setting' => $this->setting,
            'jam_pulang_limit' => '15:00:00',
        ]);
        $this->assertFalse($kedua['ok']);

        $row = DB::table('absensi_harian')->where('id', $id)->first();
        $this->assertSame(-30, (int) $row->points);
        $this->assertSame(3000.0, (float) $row->denda);
        $this->assertSame('EARLY', $row->status_pulang);
    }

    private function createSchema(): void
    {
        Schema::create('users', function ($table): void {
            $table->increments('id');
            $table->string('username')->nullable();
            $table->integer('active')->default(1);
        });
        Schema::create('absensi_harian', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->integer('id_guru')->nullable();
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
            $table->text('keterangan_denda')->nullable();
            $table->boolean('is_wfh')->default(false);
            $table->string('izin_pulang_status', 20)->nullable();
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
    }
}
