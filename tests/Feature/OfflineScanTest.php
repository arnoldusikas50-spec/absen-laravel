<?php

namespace Tests\Feature;

use App\Services\AttendancePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Scan kiosk dari outbox offline: client_at dalam toleransi ±10 menit
 * dipakai sebagai waktu tercatat; di luar itu waktu server yang dipakai.
 */
class OfflineScanTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_PERANGKAT = 'token-perangkat-offline-uji-1234567890';

    protected function tearDown(): void
    {
        AttendancePolicy::reset();

        parent::tearDown();
    }

    private function buatSiswa(int $id, string $nis, string $nama, int $idKelasSiswa): void
    {
        DB::table('master_siswa')->insert([
            'id_siswa' => $id,
            'nisn' => '00'.$nis,
            'nis' => $nis,
            'nama' => $nama,
            'username' => 'siswa'.$id,
            'nik' => '0',
            'warga_negara' => 'Indonesia',
            'uid' => 'uji-offline-siswa-'.$id,
        ]);
        DB::table('kelas_siswa')->insert([
            'id_kelas_siswa' => $idKelasSiswa,
            'id_tp' => 1,
            'id_smt' => 1,
            'id_siswa' => $id,
            'id_kelas' => 1,
        ]);
    }

    private function setUpScan(): void
    {
        DB::table('master_tp')->insert(['id_tp' => 1, 'tahun' => '2026/2027', 'active' => 1]);
        DB::table('master_smt')->insert(['id_smt' => 1, 'smt' => '1', 'nama_smt' => 'Ganjil', 'active' => 1]);
        DB::table('level_kelas')->insert(['id_level' => 1, 'level' => 10]);
        DB::table('master_kelas')->insert([
            'id_kelas' => 1,
            'id_tp' => 1,
            'id_smt' => 1,
            'nama_kelas' => 'X RPL 1',
            'level_id' => 1,
        ]);
        // Jam masuk dibuat relatif terhadap waktu tes (±30 menit dari
        // sekarang) agar jendela scan selalu terbuka kapan pun test jalan:
        // dibuka 1 jam sebelum jam_masuk, jadi client_at (sekarang−4 mnt)
        // dan waktu server sama-sama di dalam jendela.
        DB::table('absensi_setting')->insert([
            'jam_masuk' => date('H:i:s', time() + 1800),
            'jam_pulang' => date('H:i:s', time() + 28800),
        ]);
        DB::table('absensi_lokasi')->insert([
            'nama_lokasi' => 'Sekolah Uji',
            'lat' => -5.147,
            'lng' => 119.43,
            'radius_meter' => 100,
        ]);
        DB::table('kiosk_devices')->insert([
            'nama' => 'Tablet Offline',
            'token_hash' => hash('sha256', self::TOKEN_PERANGKAT),
            'aktif' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, string> */
    private function payloadScan(string $nis, string $clientAt): array
    {
        return [
            'qr_value' => $nis,
            'mode' => 'masuk',
            'lat' => '-5.1471',
            'lng' => '119.4301',
            'accuracy' => '25',
            'client_at' => $clientAt,
        ];
    }

    public function test_scan_offline_dalam_toleransi_tercatat_dengan_waktu_klien(): void
    {
        $this->setUpScan();
        $this->buatSiswa(11, '24010011', 'Siswa Offline', 1);

        $clientTs = time() - 240; // 4 menit lalu, dalam toleransi
        $response = $this->post(
            'scanner/scan',
            $this->payloadScan('24010011', date('Y-m-d H:i:s', $clientTs)),
            ['X-Kiosk-Token' => self::TOKEN_PERANGKAT]
        );

        $response->assertOk()->assertJson(['status' => true]);
        $row = DB::table('presensi_siswa')->where('id_siswa', 11)->first();
        $this->assertNotNull($row, 'Scan offline harus tercatat setelah flush.');
        $this->assertSame(date('Y-m-d', $clientTs), (string) $row->tgl);
        $this->assertSame(date('H:i:s', $clientTs), substr((string) $row->jam_masuk, 0, 8));
    }

    public function test_client_at_terlalu_lama_diabaikan_memakai_waktu_server(): void
    {
        $this->setUpScan();
        $this->buatSiswa(12, '24010012', 'Siswa Lama', 1);

        $clientTs = time() - 3600; // 1 jam lalu: di luar toleransi ±10 menit
        $response = $this->post(
            'scanner/scan',
            $this->payloadScan('24010012', date('Y-m-d H:i:s', $clientTs)),
            ['X-Kiosk-Token' => self::TOKEN_PERANGKAT]
        );

        $response->assertOk();
        $row = DB::table('presensi_siswa')->where('id_siswa', 12)->first();
        $this->assertNotNull($row);
        $this->assertNotSame(date('H:i:s', $clientTs), substr((string) $row->jam_masuk, 0, 8));
        $this->assertSame(date('Y-m-d'), (string) $row->tgl);
    }
}
