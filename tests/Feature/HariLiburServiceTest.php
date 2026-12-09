<?php

namespace Tests\Feature;

use App\Services\HariLiburService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HariLiburServiceTest extends TestCase
{
    use RefreshDatabase;

    private HariLiburService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new HariLiburService;
    }

    public function test_save_single_rejects_invalid_date_and_accepts_valid(): void
    {
        $bad = $this->service->save(['keterangan' => 'Libur', 'tanggal' => '2026-02-30']);
        $this->assertFalse($bad['status']);

        $good = $this->service->save(['keterangan' => 'Libur Nasional', 'tanggal' => '2026-06-01']);
        $this->assertTrue($good['status']);
        $this->assertDatabaseHas('absensi_hari_libur', ['tanggal' => '2026-06-01', 'keterangan' => 'Libur Nasional']);
    }

    public function test_save_edit_rejects_conflicting_date(): void
    {
        $this->service->save(['keterangan' => 'A', 'tanggal' => '2026-06-01']);
        $this->service->save(['keterangan' => 'B', 'tanggal' => '2026-06-02']);
        $idB = (int) DB::table('absensi_hari_libur')->where('tanggal', '2026-06-02')->value('id');

        $result = $this->service->save(['id' => $idB, 'keterangan' => 'B2', 'tanggal' => '2026-06-01']);

        $this->assertFalse($result['status']);
        $this->assertDatabaseHas('absensi_hari_libur', ['id' => $idB, 'tanggal' => '2026-06-02']);
    }

    public function test_save_range_rejects_over_366_days_and_inserts_range(): void
    {
        $tooLong = $this->service->save([
            'is_range' => '1', 'keterangan' => 'Panjang',
            'tanggal_mulai' => '2026-01-01', 'tanggal_selesai' => '2027-06-01',
        ]);
        $this->assertFalse($tooLong['status']);

        $ok = $this->service->save([
            'is_range' => '1', 'keterangan' => 'Libur Panjang',
            'tanggal_mulai' => '2026-12-24', 'tanggal_selesai' => '2026-12-26',
        ]);
        $this->assertTrue($ok['status']);
        $this->assertSame(3, DB::table('absensi_hari_libur')->where('keterangan', 'Libur Panjang')->count());
    }

    public function test_delete_validates_existence(): void
    {
        $this->assertFalse($this->service->delete(0)['status']);
        $this->assertFalse($this->service->delete(99999)['status']);

        $this->service->save(['keterangan' => 'Hapus', 'tanggal' => '2026-07-01']);
        $id = (int) DB::table('absensi_hari_libur')->where('tanggal', '2026-07-01')->value('id');

        $this->assertTrue($this->service->delete($id)['status']);
        $this->assertDatabaseMissing('absensi_hari_libur', ['id' => $id]);
    }

    public function test_sync_rejects_year_zero_and_invalid_year(): void
    {
        $this->assertFalse($this->service->sync('0')['status']);
        $this->assertFalse($this->service->sync('1999')['status']);
    }

    public function test_sync_inserts_valid_entries_and_skips_invalid_ones(): void
    {
        $year = (int) date('Y');
        Http::fake([
            'dayoffapi.vercel.app/*' => Http::response([
                ['tanggal' => $year.'-01-01', 'keterangan' => 'Tahun Baru', 'is_cuti' => false],
                ['tanggal' => $year.'-05-01', 'keterangan' => 'Hari Buruh', 'is_cuti' => true],
                ['tanggal' => 'bukan-tanggal', 'keterangan' => 'Rusak', 'is_cuti' => false],
                ['tanggal' => ($year - 1).'-01-01', 'keterangan' => 'Tahun Lalu', 'is_cuti' => false],
                ['tanggal' => $year.'-01-01', 'keterangan' => 'Duplikat', 'is_cuti' => false],
            ], 200),
        ]);

        $result = $this->service->sync((string) $year);

        $this->assertTrue($result['status']);
        $this->assertSame(2, $result['added']);
        $this->assertGreaterThanOrEqual(3, $result['skipped']);
        $this->assertDatabaseHas('absensi_hari_libur', ['tanggal' => $year.'-01-01', 'keterangan' => 'Tahun Baru']);
        $this->assertDatabaseHas('absensi_hari_libur', ['tanggal' => $year.'-05-01', 'keterangan' => 'Hari Buruh (Cuti Bersama)']);
        $this->assertDatabaseMissing('absensi_hari_libur', ['keterangan' => 'Tahun Lalu']);
    }
}
