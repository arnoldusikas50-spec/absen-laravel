<?php

namespace Tests\Feature;

use App\Models\BelSekolahModel;
use App\Services\JadwalBentrokService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class JadwalBentrokDanBelTest extends TestCase
{
    use RefreshDatabase;

    private int $tpId = 1;

    private int $smtId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('master_tp')->insert([
            'id_tp' => $this->tpId,
            'tahun' => '2026/2027',
            'active' => 1,
        ]);
        DB::table('master_smt')->insert([
            'id_smt' => $this->smtId,
            'smt' => 'Ganjil',
            'nama_smt' => 'Ganjil',
            'active' => 1,
        ]);
        DB::table('absensi_setting')->insert([
            'id' => 1,
            'hari_libur_mingguan' => 'Minggu',
        ]);
        DB::table('level_kelas')->insertOrIgnore([
            'id_level' => 10,
            'level' => 'X',
        ]);
        DB::table('master_kelas')->insert([
            ['id_kelas' => 1, 'id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'nama_kelas' => 'X-A', 'level_id' => 10, 'jurusan_id' => 0],
            ['id_kelas' => 2, 'id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'nama_kelas' => 'X-B', 'level_id' => 10, 'jurusan_id' => 0],
        ]);
        DB::table('master_mapel')->insert([
            ['id_mapel' => 1, 'nama_mapel' => 'Matematika', 'kode' => 'MTK', 'urutan' => 1],
            ['id_mapel' => 2, 'nama_mapel' => 'Bahasa Indonesia', 'kode' => 'IND', 'urutan' => 2],
        ]);
        DB::table('master_guru')->insert([
            'id_guru' => 10,
            'nip' => '1001',
            'nama_guru' => 'Pak Budi',
        ]);
        DB::table('jabatan_guru')->insert([
            'id_jabatan_guru' => '1',
            'id_guru' => 10,
            'id_jabatan' => 4,
            'id_kelas' => 0,
            'id_tp' => $this->tpId,
            'id_smt' => $this->smtId,
            'mapel_kelas' => serialize([
                ['id_mapel' => 1, 'kelas_mapel' => [['kelas' => 1], ['kelas' => 2]]],
            ]),
        ]);
    }

    public function test_audit_mendeteksi_bentrok_guru_dan_kelas(): void
    {
        DB::table('kelas_jadwal_mapel')->insert([
            // Pak Budi di X-A 07:00-08:30
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'id_kelas' => 1, 'id_hari' => 1, 'jam_ke' => 1, 'id_mapel' => 1, 'dari' => '07:00', 'sampai' => '08:30'],
            // Bentrok guru: Pak Budi juga di X-B 08:00-09:00
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'id_kelas' => 2, 'id_hari' => 1, 'jam_ke' => 2, 'id_mapel' => 1, 'dari' => '08:00', 'sampai' => '09:00'],
            // Bentrok kelas: X-A juga ada Bahasa Indonesia 08:00-09:00
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'id_kelas' => 1, 'id_hari' => 1, 'jam_ke' => 2, 'id_mapel' => 2, 'dari' => '08:00', 'sampai' => '09:00'],
        ]);

        $audit = (new JadwalBentrokService)->audit($this->tpId, $this->smtId);

        $this->assertFalse($audit['clean']);
        $this->assertCount(1, $audit['bentrok_guru']);
        $this->assertCount(1, $audit['bentrok_kelas']);
        $this->assertSame('Pak Budi', $audit['bentrok_guru'][0]['nama_guru']);
    }

    public function test_generate_batch_conflict_check(): void
    {
        $queued = [
            ['id_kelas' => 1, 'id_hari' => 1, 'id_guru' => 10, 'dari' => '07:00', 'sampai' => '08:30'],
        ];

        $this->assertNotNull(JadwalBentrokService::adaBentrokDiBatch($queued, 1, 1, 20, '08:00', '09:00'));
        $this->assertNotNull(JadwalBentrokService::adaBentrokDiBatch($queued, 1, 2, 10, '08:00', '09:00'));
        $this->assertNull(JadwalBentrokService::adaBentrokDiBatch($queued, 1, 2, 20, '08:00', '09:00'));
        $this->assertNull(JadwalBentrokService::adaBentrokDiBatch($queued, 1, 1, 10, '08:30', '09:15'));
    }

    public function test_bel_sekolah_generate_dan_due_now(): void
    {
        DB::table('kelas_jadwal_mapel')->insert([
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'id_kelas' => 1, 'id_hari' => 1, 'jam_ke' => 1, 'id_mapel' => 1, 'dari' => '07:00', 'sampai' => '07:45'],
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'id_kelas' => 1, 'id_hari' => 1, 'jam_ke' => 2, 'id_mapel' => -1, 'dari' => '09:30', 'sampai' => '09:45'],
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'id_kelas' => 1, 'id_hari' => 1, 'jam_ke' => 3, 'id_mapel' => 2, 'dari' => '09:45', 'sampai' => '11:15'],
        ]);

        $belModel = new BelSekolahModel;
        $gen = $belModel->generateDariJadwalKbm($this->tpId, $this->smtId, true);

        // 07:00 masuk, 09:30 istirahat, 09:45 ganti_jam, 11:15 pulang
        $this->assertSame(4, $gen['inserted']);

        // Senin 2026-12-21 pukul 07:00 -> 1 bel jatuh tempo
        $due = $belModel->getDueNow('2026-12-21', '07:00');
        $this->assertCount(1, $due);
        $this->assertSame('masuk', $due[0]->jenis);

        // Setelah ditandai sudah berbunyi, tidak muncul lagi hari itu
        $belModel->markRung((int) $due[0]->id, '2026-12-21');
        $this->assertCount(0, $belModel->getDueNow('2026-12-21', '07:00'));

        // Minggu 2026-12-20 adalah hari libur -> kosong
        $this->assertCount(0, $belModel->getDueNow('2026-12-20', '07:00'));
    }

    public function test_bel_bentrok_pada_jam_dan_hari_tertentu(): void
    {
        $belModel = new BelSekolahModel;
        $belModel->initialize();

        DB::table('bel_sekolah')->insert([
            'nama' => 'Bel Masuk', 'hari' => 1, 'jam' => '07:00', 'jenis' => 'masuk',
            'nada' => 'classic', 'durasi_detik' => 5, 'aktif' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Hari & jam sama -> bentrok
        $this->assertNotNull($belModel->bentrokPada('07:00', 1));
        // Jam sama tetapi hari lain -> tidak bentrok
        $this->assertNull($belModel->bentrokPada('07:00', 2));
        // Hari "semua hari" (0) tumpang tindih dengan jadwal hari tertentu
        $this->assertNotNull($belModel->bentrokPada('07:00', 0));
        // Jadwal baru nonaktif tidak pernah bentrok
        $this->assertNull($belModel->bentrokPada('07:00', 1, false));
    }

    public function test_bel_terlewat_tetap_dibunyikan_dalam_toleransi(): void
    {
        $belModel = new BelSekolahModel;
        $belModel->initialize();

        DB::table('bel_sekolah')->insert([
            'nama' => 'Bel Masuk', 'hari' => 1, 'jam' => '07:00', 'jenis' => 'masuk',
            'nada' => 'classic', 'durasi_detik' => 5, 'aktif' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // Display baru dibuka 4 menit setelah bel masuk: masih dalam toleransi 5 menit
        $this->assertCount(1, $belModel->getDueNow('2026-12-21', '07:04'));
        // Lewat dari toleransi: tidak dibunyikan susul agar tidak membingungkan
        $this->assertCount(0, $belModel->getDueNow('2026-12-21', '07:06'));
        // Toleransi 0 = perilaku persis menit itu saja
        $this->assertCount(0, $belModel->getDueNow('2026-12-21', '07:04', 0));
    }
}
