<?php

namespace Tests\Feature;

use App\Services\AttendancePenaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendancePenaltyCapTest extends TestCase
{
    use RefreshDatabase;

    public function test_apply_monthly_cap_without_lock_sums_current_month_fines(): void
    {
        DB::table('absensi_harian')->insert([
            ['user_id' => 887, 'tgl' => '2026-12-05', 'denda' => 3000],
            ['user_id' => 887, 'tgl' => '2026-12-20', 'denda' => 2000],
            // Bulan lain dan user lain tidak boleh ikut terhitung.
            ['user_id' => 887, 'tgl' => '2026-11-15', 'denda' => 9999],
            ['user_id' => 888, 'tgl' => '2026-12-05', 'denda' => 7777],
        ]);

        $setting = (object) ['max_denda_bulan' => 10000];
        $service = new AttendancePenaltyService;

        // Terpakai bulan ini: 5000, sisa cap: 5000.
        $this->assertSame(
            ['total' => 4000.0, 'capped' => false],
            $service->applyMonthlyCap(887, '2026-12-11', 4000, $setting)
        );

        $this->assertSame(
            ['total' => 5000.0, 'capped' => true],
            $service->applyMonthlyCap(887, '2026-12-11', 6000, $setting)
        );
    }
}
