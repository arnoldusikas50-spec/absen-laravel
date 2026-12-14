<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Halaman laporan piket mobile (bukan PDF) harus menampilkan badge BDR per
 * kelas dan angka BDR di judul seksi "Rekap Siswa per Kelas", dengan pola
 * yang sama seperti pesan rekap: hanya muncul bila ada siswa BDR.
 */
class PiketLaporanBdrViewTest extends TestCase
{
    /**
     * Rekap siswa satu kelas (X-1, 30 siswa) beserta totalnya.
     *
     * @return array{kelas: array<int, object>, total: array<string, int>}
     */
    private function rekapSiswa(int $hadir, int $telat, int $bdr): array
    {
        $baris = [
            'total' => 30,
            'r_hadir' => $hadir,
            'r_telat' => $telat,
            'r_sakit' => 0,
            'r_izin' => 0,
            'r_alpha' => 0,
            'r_bdr' => $bdr,
            'r_tanpa_pulang' => 0,
            'r_belum' => 0,
        ];

        return [
            'kelas' => [(object) (['id_kelas' => 1, 'nama_kelas' => 'X-1'] + $baris)],
            'total' => $baris,
        ];
    }

    /**
     * @param  array{kelas: array<int, object>, total: array<string, int>}  $rekap
     * @return array<string, mixed>
     */
    private function dataView(array $rekap): array
    {
        return [
            'title' => 'Rekap Laporan Piket',
            'tanggal' => '2026-12-14',
            'filter_kelas' => 0,
            'filter_mapel' => 0,
            'bdr_seluruh' => null,
            'divergensi' => [],
            'kelas_list' => [1 => 'X-1'],
            'mapel_list' => [],
            'summary' => ['total_slot' => 0, 'jurnal_isi' => 0, 'piket_isi' => 0, 'absen_masuk' => 0, 'kejadian' => 0],
            'monitoring' => ['total_slot' => 0],
            'siswa_rekap' => $rekap,
            'guru_rekap' => ['list' => [], 'tepat' => 0, 'telat' => 0, 'belum' => 0, 'total' => 0],
            'belajar_rekap' => ['kelas' => [], 'terisi' => 0, 'total_slot' => 0, 'persen' => 0],
            'report' => [],
        ];
    }

    private function renderHalaman(int $hadir, int $telat, int $bdr): string
    {
        return view('members.guru.piket_laporan_mobile', $this->dataView($this->rekapSiswa($hadir, $telat, $bdr)))->render();
    }

    public function test_halaman_menampilkan_bdr_per_kelas_dan_di_judul(): void
    {
        $html = $this->renderHalaman(18, 1, 11);

        // Badge BDR di baris kelas.
        $this->assertStringContainsString('>BDR 11</span>', $html);
        // Angka BDR di judul seksi rekap siswa.
        $this->assertStringContainsString('Hadir 19/30 (63%) • BDR 11', $html);
    }

    public function test_halaman_tanpa_bdr_tidak_menampilkan_badge_atau_angka_bdr(): void
    {
        $html = $this->renderHalaman(29, 1, 0);

        $this->assertStringNotContainsString('>BDR ', $html);
        $this->assertStringNotContainsString('• BDR', $html);
    }
}
