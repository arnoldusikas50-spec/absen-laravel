<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Services\RekapPdfService;

/**
 * Helper periode rekap bersama modul presensi umum dan denda.
 */
trait RekapPeriodeHelpers
{
    /**
     * Periode (bulan, tahun) untuk halaman rekap.
     *
     * Tanpa validasi, `?bulan=13` lolos ke MONTH(tgl) sebagai angka liar dan
     * `sprintf('%04d-%02d-01')` melepas '2026-13-01' yang tidak dapat dibaca
     * strtotime — rentang tanggal rekap lalu jatuh ke 1970/Januari tahun
     * berikutnya dan kolom bulanan bergeser. Nilai tidak valid dikembalikan ke
     * periode berjalan (sama seperti default halaman), bukan ditolak, supaya
     * tautan lama tetap terbuka.
     *
     * @return array{int,int}
     */
    private function periodeRekap(mixed $bulan, mixed $tahun): array
    {
        $b = static::intVal($bulan);
        $y = static::intVal($tahun);

        if ($b < 1 || $b > 12) {
            $b = (int) date('n');
        }
        if ($y < 2000 || $y > (int) date('Y') + 1) {
            $y = (int) date('Y');
        }

        return [$b, $y];
    }

    /**
     * Rentang [awal, akhir) untuk satu bulan — pengganti sargable dari
     * MONTH(col)=b AND YEAR(col)=y / col LIKE 'Y-m%' yang tidak bisa
     * memakai indeks tanggal.
     *
     * @return array{string, string}
     */
    private function rentangBulanTgl(int $bulan, int $tahun): array
    {
        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);

        return [$awal, date('Y-m-d', strtotime($awal.' +1 month') ?: time())];
    }

    /**
     * Terima "9", "09", atau "2026-09" supaya tidak ada yang bisa mengirim
     * periode di luar 12 bulan dan membuat PDF kosong.
     */
    private function normalizeBulan(string $bulan): string
    {
        $bulan = trim(static::strVal($bulan));

        if (preg_match('/^\d{4}-\d{1,2}$/', $bulan) === 1) {
            $bulan = substr(static::strVal($bulan), 5);
        }

        return str_pad((string) static::intVal($bulan), 2, '0', STR_PAD_LEFT);
    }

    private function normalizeTahun(string $tahun): string
    {
        $tahun = trim(static::strVal($tahun));

        if (preg_match('/^\d{4}-\d{2}$/', $tahun) === 1) {
            $tahun = substr(static::strVal($tahun), 0, 4);
        }

        return (string) static::intVal($tahun);
    }

    /**
     * Peta alpha bulanan yang sudah disaring untuk tampilan:
     * item + total_denda hanya untuk tanggal BOLONG (tanpa baris berdenda),
     * tanpa hari ini, streak kontinu (pindai mundur 62 hari).
     * count = semua hari alpha pada bulan itu (tercatat + bolong, tanpa hari ini).
     *
     * @return array<int, array{count:int, missing_count:int, total_denda:float, items:list<array<string, mixed>>}>
     */
    private function filteredAlphaMonthMap(string $startDate, string $endDate, ?object $setting): array
    {
        return (new RekapPdfService)->filteredAlphaMonthMap($startDate, $endDate, $setting);
    }

    private function hapusPdfSementara(string $path): void
    {
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }
}
