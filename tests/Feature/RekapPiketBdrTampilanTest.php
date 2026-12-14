<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Laporan piket harian (PDF dan halaman web) harus menampilkan jumlah siswa
 * BDR per kelas, sama seperti pesan rekap piket.
 */
class RekapPiketBdrTampilanTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $total
     * @return array<string, mixed>
     */
    private function dataPdf(object $kelas, array $total): array
    {
        return [
            'tanggal' => '2026-12-14',
            'hari_ini' => 'Senin',
            'setting' => (object) ['nama_sekolah' => 'Sekolah Uji'],
            'tp_active' => (object) ['tahun' => '2026/2027'],
            'smt_active' => (object) ['smt' => '1'],
            'piket_crew' => [],
            'summary' => [],
            'tamu' => [],
            'kejadian' => [],
            'siswa_rekap' => ['kelas' => [$kelas], 'total' => $total],
            'guru_rekap' => ['list' => [], 'tepat' => 0, 'telat' => 0, 'belum' => 0, 'total' => 0],
            'belajar_rekap' => ['kelas' => [], 'terisi' => 0, 'total_slot' => 0, 'persen' => 0, 'materi_count' => 0],
            'report' => [],
            'guru' => null,
        ];
    }

    public function test_pdf_menampilkan_kolom_bdr_bila_ada_siswa_bdr(): void
    {
        $html = view('members.guru.piket_laporan_pdf', $this->dataPdf(
            (object) [
                'nama_kelas' => 'X-1', 'total' => 30,
                'r_hadir' => 18, 'r_telat' => 1, 'r_sakit' => 0, 'r_izin' => 0,
                'r_alpha' => 0, 'r_bdr' => 11, 'r_tanpa_pulang' => 0, 'r_belum' => 0,
            ],
            [
                'total' => 30,
                'r_hadir' => 18, 'r_telat' => 1, 'r_sakit' => 0, 'r_izin' => 0,
                'r_alpha' => 0, 'r_bdr' => 11, 'r_tanpa_pulang' => 0, 'r_belum' => 0,
            ],
        ))->render();

        $this->assertStringContainsString('>BDR</th>', $html);
        $this->assertStringContainsString('<td class="text-center">11</td>', $html);
    }

    public function test_pdf_tanpa_bdr_tidak_menambah_kolom_bdr(): void
    {
        $html = view('members.guru.piket_laporan_pdf', $this->dataPdf(
            (object) [
                'nama_kelas' => 'X-1', 'total' => 30,
                'r_hadir' => 29, 'r_telat' => 1, 'r_sakit' => 0, 'r_izin' => 0,
                'r_alpha' => 0, 'r_bdr' => 0, 'r_tanpa_pulang' => 0, 'r_belum' => 0,
            ],
            [
                'total' => 30,
                'r_hadir' => 29, 'r_telat' => 1, 'r_sakit' => 0, 'r_izin' => 0,
                'r_alpha' => 0, 'r_bdr' => 0, 'r_tanpa_pulang' => 0, 'r_belum' => 0,
            ],
        ))->render();

        $this->assertStringNotContainsString('>BDR</th>', $html);
    }
}
