<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Libraries\SuratNomor;
use App\Libraries\SuratTeguranLevel;
use App\Services\AttendancePenaltyService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper surat teguran: hitung alpha periode, gate surat belum dibaca, dan payload daftar.
 */
trait TeguranHelpers
{
    /**
     * Hitung alpha untuk periode (bulan/tahun) seorang guru — menggunakan
     * AttendancePenaltyService::calculateTeacherMonthlyAlpha sebagai standar tunggal.
     */
    private function alphaForLetterPeriod(int $userId, int $bulan, int $tahun, ?object $setting): int
    {
        try {
            $penaltyService = new AttendancePenaltyService;

            return $penaltyService->calculateTeacherMonthlyAlpha($userId, $bulan, $tahun, $setting);
        } catch (\Throwable $e) {
            Log::error('alphaForLetterPeriod gagal: '.$e->getMessage());

            return 0;
        }
    }

    /**
     * Surat teguran aktif milik guru yang BELUM dikonfirmasi untuk satu bulan.
     *
     * Syarat: status != dibatalkan, ack_at IS NULL, bulan & tahun yang sedang
     * berjalan. Tanpa filter bulan, surat lama bulan lalu ikut memunculkan
     * popup setiap hari selamanya.
     *
     * Setiap level (3/7/10) adalah baris terpisah dengan ack_at sendiri, jadi
     * guru menerima notifikasi berjenjang: 3 hari -> konfirmasi, 7 hari ->
     * notifikasi lagi, 10 hari -> notifikasi lagi, untuk bulan yang sama.
     *
     * @return array<int, \stdClass>
     */
    private function pendingTeguranGate(int $idGuru, int $bulan, int $tahun, Connection $db): array
    {
        if ($idGuru <= 0 || $bulan < 1 || $bulan > 12 || $tahun < 2000) {
            return [];
        }

        try {
            if (! Schema::hasTable('absensi_surat_teguran')) {
                return [];
            }

            $builder = $db->table('absensi_surat_teguran')
                ->where('id_guru', $idGuru)
                ->where('bulan', $bulan)
                ->where('tahun', $tahun);

            if (Schema::hasColumn('absensi_surat_teguran', 'status')) {
                $builder->where('status', '!=', 'dibatalkan');
            }
            if (Schema::hasColumn('absensi_surat_teguran', 'ack_at')) {
                $builder->whereNull('ack_at');
            }

            return $builder->orderBy('level', 'asc')
                ->orderBy('nomor_urut', 'asc')
                ->limit(10)
                ->get()
                ->all();
        } catch (\Throwable $e) {
            Log::error('[pendingTeguranGate] '.$e->getMessage());

            return [];
        }
    }

    /**
     * Bentuk payload JSON daftar surat teguran untuk UI.
     *
     * @param  array<array-key, \stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function teguranListPayload(array $rows): array
    {
        $namaBulan = [1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'];

        $data = [];
        foreach ($rows as $r) {
            $lvl = static::intVal($r->level ?? 0);
            $data[] = [
                'id' => static::intVal($r->id),
                'nomor' => SuratNomor::build(
                    static::intVal($r->nomor_urut ?? 0),
                    static::intVal($r->bulan ?? 0),
                    static::intVal($r->tahun ?? 0),
                    null,
                    $lvl,
                    ! empty($r->created_at) ? date('d-m-Y', (strtotime(static::strVal($r->created_at)) ?: time())) : null
                ),
                'level' => $lvl,
                'level_text' => isset(SuratTeguranLevel::list()[$lvl])
                    ? SuratTeguranLevel::label($lvl)
                    : "TINGKAT ({$lvl} Hari)",
                'bulan' => static::intVal($r->bulan ?? 0),
                'bulan_text' => $namaBulan[static::intVal($r->bulan ?? 0)] ?? '',
                'tahun' => static::intVal($r->tahun ?? 0),
                'download_url' => url('presensi/surat/'.static::intVal($r->id)),
            ];
        }

        return $data;
    }
}
