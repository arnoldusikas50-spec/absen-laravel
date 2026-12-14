<?php

namespace Tests\Feature;

use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pesan rekap piket harus menyebut jumlah siswa BDR per kelas dan totalnya,
 * supaya angka total siswa tidak terlihat tidak cocok dengan angka hadir
 * pada hari BDR sebagian kelas.
 */
class RekapPiketBdrMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_pesan_menampilkan_bdr_per_kelas_dan_total(): void
    {
        $msg = (new NotificationService)->renderRekapPiket([
            'tanggal' => 'Senin, 14 Desember 2026',
            'petugas' => ['Bu Ani'],
            'siswa' => [[
                'nama_kelas' => 'X-1',
                'total' => 30,
                'H' => 18, 'T' => 1, 'S' => 0, 'I' => 0, 'A' => 0, 'B' => 11,
                'masuk' => 18, 'pulang' => 17, 'tanpa_pulang' => 1, 'belum' => 0,
            ]],
            'siswa_total' => [
                'total' => 30,
                'H' => 18, 'T' => 1, 'S' => 0, 'I' => 0, 'A' => 0, 'B' => 11,
                'masuk' => 18, 'pulang' => 17, 'tanpa_pulang' => 1, 'belum' => 0,
            ],
            'guru_hadir_total' => 10,
            'guru_absen' => [],
        ]);

        $this->assertStringContainsString('BDR: 11', $msg);
        $this->assertStringContainsString('BDR 11', $msg);
    }

    public function test_tanpa_bdr_angka_bdr_tidak_muncul(): void
    {
        $msg = (new NotificationService)->renderRekapPiket([
            'tanggal' => 'Senin, 14 Desember 2026',
            'siswa' => [[
                'nama_kelas' => 'X-1',
                'total' => 30,
                'H' => 29, 'T' => 1, 'S' => 0, 'I' => 0, 'A' => 0, 'B' => 0,
                'masuk' => 29, 'pulang' => 28, 'tanpa_pulang' => 1, 'belum' => 0,
            ]],
            'siswa_total' => [
                'total' => 30,
                'H' => 29, 'T' => 1, 'S' => 0, 'I' => 0, 'A' => 0, 'B' => 0,
                'masuk' => 29, 'pulang' => 28, 'tanpa_pulang' => 1, 'belum' => 0,
            ],
        ]);

        $this->assertStringNotContainsString('BDR', $msg);
    }
}
