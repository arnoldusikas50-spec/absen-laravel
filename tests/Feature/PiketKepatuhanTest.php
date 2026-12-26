<?php

namespace Tests\Feature;

use App\Models\PiketJadwalModel;
use App\Models\PiketPelaksanaanModel;
use App\Models\PiketPenggantiModel;
use App\Services\AttendancePolicy;
use App\Services\PiketKepatuhanService;
use App\Services\WajibJurnalPulangService;
use App\Services\WajibPiketPulangService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PiketKepatuhanTest extends TestCase
{
    use RefreshDatabase;

    private string $tanggal = '2026-12-21'; // Senin (bukan hari libur mingguan)

    private int $tpId = 1;

    private int $smtId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        // Master TP & SMT aktif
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

        // Pastikan setting tidak meliburkan hari Senin
        DB::table('absensi_setting')->insert([
            'id' => 1,
            'hari_libur_mingguan' => 'Minggu',
            'wajib_jurnal_sebelum_pulang' => 1,
            'wajib_jurnal_tervalidasi_sebelum_pulang' => 0,
            'wajib_piket_sebelum_pulang' => 0,
            'piket_mode_sanksi' => 'blokir',
        ]);

        // 3 guru test
        foreach ([101 => 'Guru Satu', 102 => 'Guru Dua', 103 => 'Guru Pengganti'] as $id => $nama) {
            DB::table('users')->insert([
                'id' => $id,
                'ip_address' => '127.0.0.1',
                'username' => 'guru'.$id,
                'email' => "guru{$id}@example.test",
                'password' => bcrypt('secret'),
                'created_on' => time(),
                'active' => 1,
            ]);
            DB::table('master_guru')->insert([
                'id_guru' => $id,
                'id_user' => $id,
                'nip' => (string) $id,
                'nama_guru' => $nama,
            ]);
        }

        // Jadwal piket Senin: Guru 101 dan Guru 102
        (new PiketJadwalModel)->newQuery()->insert([
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'hari' => 'Senin', 'id_guru' => 101, 'urutan' => 1],
            ['id_tp' => $this->tpId, 'id_smt' => $this->smtId, 'hari' => 'Senin', 'id_guru' => 102, 'urutan' => 2],
        ]);
    }

    public function test_tahap_1_pelaksanaan_dan_hitung_aktivitas_manual(): void
    {
        $model = new PiketPelaksanaanModel;

        // Mulai piket
        $row = $model->mulai($this->tanggal, 101, $this->tpId, $this->smtId, 101);
        $this->assertNotNull($row);
        $this->assertSame(PiketPelaksanaanModel::STATUS_BERJALAN, $row->status);

        // Tambah data manual dan otomatis (created_by = null)
        DB::table('piket_tamu')->insert([
            ['tanggal' => $this->tanggal, 'nama' => 'Tamu Manual', 'created_by' => 101],
            ['tanggal' => $this->tanggal, 'nama' => 'Tamu Tanpa Audit', 'created_by' => null],
        ]);
        DB::table('piket_kejadian')->insert([
            ['tanggal' => $this->tanggal, 'jenis' => 'Pelanggaran', 'keterangan' => 'Test', 'created_by' => 101],
        ]);

        $akt = PiketPelaksanaanModel::hitungAktivitasManual($this->tanggal, 101);
        $this->assertSame(1, $akt['tamu']);
        $this->assertSame(1, $akt['kejadian']);
        $this->assertSame(2, $akt['total']);

        // Catat aksi & tutup tugas
        PiketPelaksanaanModel::catatAksi($this->tanggal, 101, $this->tpId, $this->smtId, 101, 'Input tamu');
        $done = $model->selesai($this->tanggal, 101, $this->tpId, $this->smtId, 101, false, 'Selesai');
        $this->assertSame(PiketPelaksanaanModel::STATUS_SELESAI, $done->status);
        $this->assertSame(1, (int) $done->jumlah_aksi);
    }

    public function test_tahap_2_pengganti_mengalihkan_kewajiban_dan_petugas_validasi(): void
    {
        DB::table('piket_pengganti')->insert([
            'tanggal' => $this->tanggal,
            'id_guru_asli' => 101,
            'id_guru_pengganti' => 103,
            'alasan' => 'Dinas luar',
            'status' => PiketPenggantiModel::STATUS_DISETUJUI,
        ]);

        $this->assertTrue(PiketPenggantiModel::sudahDigantikan($this->tanggal, 101));
        $this->assertTrue(PiketPenggantiModel::isPenggantiAktif($this->tanggal, 103));
        $this->assertFalse(WajibPiketPulangService::punyaKewajibanPiket(101, $this->tanggal, $this->tpId, $this->smtId));
        $this->assertTrue(WajibPiketPulangService::punyaKewajibanPiket(103, $this->tanggal, $this->tpId, $this->smtId));

        $petugas = array_column(WajibJurnalPulangService::petugasValidasi($this->tanggal), 'id_guru');
        $this->assertNotContains(101, $petugas);
        $this->assertContains(102, $petugas);
        $this->assertContains(103, $petugas);
    }

    public function test_tahap_3_gate_wajib_piket_sebelum_pulang(): void
    {
        // Saat nonaktif: lolos
        $settingOff = (object) ['wajib_piket_sebelum_pulang' => 0, 'piket_mode_sanksi' => 'blokir'];
        $this->assertNull(WajibPiketPulangService::gate(101, $this->tanggal, $settingOff, 'Guru Satu'));

        // Saat aktif mode blokir & belum selesai: tertahan
        $settingBlock = (object) ['wajib_piket_sebelum_pulang' => 1, 'piket_mode_sanksi' => 'blokir'];
        $gate = WajibPiketPulangService::gate(101, $this->tanggal, $settingBlock, 'Guru Satu');
        $this->assertNotNull($gate);
        $this->assertTrue($gate['blocked']);
        $this->assertSame('blokir', $gate['mode']);

        // Saat aktif mode peringatan & belum selesai: tidak memblokir
        $settingWarn = (object) ['wajib_piket_sebelum_pulang' => 1, 'piket_mode_sanksi' => 'peringatan'];
        $gateWarn = WajibPiketPulangService::gate(101, $this->tanggal, $settingWarn, 'Guru Satu');
        $this->assertNotNull($gateWarn);
        $this->assertFalse($gateWarn['blocked']);
        $this->assertSame('peringatan', $gateWarn['mode']);

        // Setelah tugas piket ditutup: lolos
        (new PiketPelaksanaanModel)->selesai($this->tanggal, 101, $this->tpId, $this->smtId, 101, true, 'Nihil');
        $this->assertNull(WajibPiketPulangService::gate(101, $this->tanggal, $settingBlock, 'Guru Satu'));

        // Guru yang bukan petugas piket (103 tanpa penunjukan pengganti): lolos
        $this->assertNull(WajibPiketPulangService::gate(103, $this->tanggal, $settingBlock, 'Guru Pengganti'));
    }

    public function test_tahap_4_finalisasi_dan_rekap_kepatuhan(): void
    {
        // Guru 101 selesai, Guru 102 tidak menjalankan tugas (mangkir)
        (new PiketPelaksanaanModel)->selesai($this->tanggal, 101, $this->tpId, $this->smtId, 101, false, 'OK');

        $svc = new PiketKepatuhanService;
        $summary = $svc->finalisasiHarian($this->tanggal, $this->tpId, $this->smtId);

        $this->assertSame(2, $summary['total']);
        $this->assertSame(1, $summary['selesai']);
        $this->assertSame(1, $summary['mangkir']);

        $rekap = $svc->rekapRentang('2026-12-01', '2026-12-31');
        $byId = [];
        foreach ($rekap as $r) {
            $byId[$r['id_guru']] = $r;
        }

        $this->assertSame(100.0, $byId[101]['skor_persen']);
        $this->assertSame(0.0, $byId[102]['skor_persen']);
    }

    public function test_cron_piket_finalisasi_in_process(): void
    {
        (new PiketPelaksanaanModel)->selesai($this->tanggal, 101, $this->tpId, $this->smtId, 101, false, 'OK');

        $response = app(\App\Http\Controllers\CronJobController::class)->runInternal('piketFinalisasi', [
            'tanggal' => $this->tanggal,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('selesai=1', (string) $response->getContent());
        $this->assertStringContainsString('mangkir=1', (string) $response->getContent());
    }

    public function test_jurnal_pengganti_memenuhi_slot_guru_asli(): void
    {
        // Setup kelas, mapel, penugasan Guru 101, dan slot jadwal Senin
        DB::table('level_kelas')->insertOrIgnore([
            'id_level' => 10,
            'level' => 'X',
        ]);
        DB::table('master_kelas')->insert([
            'id_kelas' => 1,
            'id_tp' => $this->tpId,
            'id_smt' => $this->smtId,
            'nama_kelas' => 'X-A',
            'level_id' => 10,
            'jurusan_id' => 0,
        ]);
        DB::table('master_mapel')->insert([
            'id_mapel' => 1,
            'nama_mapel' => 'Matematika',
            'kode' => 'MTK',
            'urutan' => 1,
        ]);
        DB::table('jabatan_guru')->insert([
            'id_jabatan_guru' => '1',
            'id_guru' => 101,
            'id_jabatan' => 4,
            'id_kelas' => 0,
            'id_tp' => $this->tpId,
            'id_smt' => $this->smtId,
            'mapel_kelas' => serialize([
                ['id_mapel' => 1, 'kelas_mapel' => [['kelas' => 1]]],
            ]),
        ]);
        DB::table('kelas_jadwal_mapel')->insert([
            'id_jadwal' => 10,
            'id_tp' => $this->tpId,
            'id_smt' => $this->smtId,
            'id_kelas' => 1,
            'id_hari' => 1, // Senin
            'jam_ke' => 1,
            'id_mapel' => 1,
            'dari' => '07:00:00',
            'sampai' => '08:00:00',
        ]);

        // Guru 103 mengisi jurnal sebagai pengganti (inval) untuk Guru 101
        DB::table('guru_jurnal')->insert([
            'id_guru' => 103,
            'id_guru_asli' => 101,
            'is_pengganti' => 1,
            'id_jadwal' => 10,
            'id_kelas' => 1,
            'id_mapel' => 1,
            'id_tp' => $this->tpId,
            'id_smt' => $this->smtId,
            'tanggal' => $this->tanggal,
            'jam_ke' => '1',
            'materi_pokok' => 'Pengganti Aljabar',
        ]);

        $status = (new \App\Models\JurnalGuruModel)->getStatusJurnalHarian(101, $this->tpId, $this->smtId, 1, $this->tanggal);
        $this->assertNotEmpty($status);
        $this->assertTrue($status[0]['sudah_dijurnal']);

        // Jurnal ganda lintas guru (Guru 102 mencoba inval sesi yang sudah diisi Guru 103 untuk Guru 101)
        $ganda = (new \App\Models\JurnalGuruModel)->adaJurnalGanda(
            102, $this->tpId, $this->smtId, $this->tanggal, '1', 1, 1, 0, 101
        );
        $this->assertTrue($ganda);
    }
}
