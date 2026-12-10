<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Services\AttendancePenaltyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper perhitungan penalti bersama modul presensi dan denda.
 * Harus tetap satu sumber: perubahan aturan di sini berlaku untuk
 * check-in, koreksi, verifikasi, maupun hitung ulang denda bulanan.
 */
trait AttendancePenaltyHelpers
{
    /** @param  object|array<string, mixed>|null  $setting */
    private function calculateProgressiveRewardPoints(int $minutes, object|array|null $setting): int
    {
        // Sumber tunggal di AttendancePenaltyService.
        if (is_array($setting)) {
            $setting = (object) $setting;
        }

        return (new AttendancePenaltyService)->calculateReward($minutes, $setting);
    }

    /**
     * @param  object|array<string, mixed>|null  $setting
     * @return array{points: int, denda: float, keterangan: string}
     */
    private function calculateProgressivePenalty(int $minutes, object|array|null $setting, string $type = 'Telat'): array
    {
        // Sumber tunggal di AttendancePenaltyService (dulu duplikat di 2 controller).
        if (is_array($setting)) {
            $setting = (object) $setting;
        }

        return (new AttendancePenaltyService)->calculatePenalty($minutes, $setting, $type);
    }

    /**
     * True bila baris absensi membawa klaim izin pulang awal yang masih
     * menahan penalti pulang awal: 'pending' (menunggu keputusan admin)
     * atau 'approved' (disetujui). 'rejected'/NULL dihitung normal.
     *
     * Dipakai semua jalur yang menghitung ulang denda/poin pulang awal
     * (recalculateCheckout, doRecalculateDate, hitung ulang bulanan,
     * approveKoreksi, absen manual) supaya status excuse tidak dihitung
     * dua kali atau menembus penahanan saat pending.
     */
    private function izinPulangMenahanPenalti(mixed $row): bool
    {
        if (! is_object($row)) {
            return false;
        }
        $st = strtolower(trim(static::strVal($row->izin_pulang_status ?? '')));

        return in_array($st, ['pending', 'approved'], true);
    }

    /**
     * Hitung ulang menyusun poin dari jam & status saja, sementara penalti
     * "tidak absen pulang" adalah fakta yang sudah terjadi di baris itu
     * (pulang_tidak_tercatat + poin_penalti_pulang). Tanpa fungsi ini setiap
     * "Hitung Ulang" menghapus potongan yang sudah jatuh — poin guru naik
     * diam-diam — atau justru meninggalkan penanda pada hari yang jam
     * pulangnya ternyata sudah tercatat.
     *
     * Mengembalikan poin final dan menulis ulang penanda di $update (pola yang
     * sama dengan applyLokasiUtama). $adaKolom false pada instalasi yang belum
     * punya kolomnya: tidak ada yang dibaca, tidak ada yang ditulis, hitung
     * ulang berjalan seperti sebelumnya.
     *
     * @param  array<string, mixed>  $update
     */
    private function terapkanPenaltiLupaPulang(
        int $points,
        object $r,
        ?string $jamPulangTs,
        bool $adaKolom,
        array &$update
    ): int {
        if (! $adaKolom || static::intVal($r->pulang_tidak_tercatat ?? 0) !== 1) {
            return $points;
        }

        if ($jamPulangTs === null) {
            // Hari masih tanpa absen pulang: potongan dipakai lagi, nilainya
            // diambil dari baris (tarif pengaturan bisa sudah berubah sejak
            // penalti itu jatuh).
            return $points - max(0, static::intVal($r->poin_penalti_pulang ?? 0));
        }

        $update['pulang_tidak_tercatat'] = 0;
        $update['poin_penalti_pulang'] = 0;

        return $points;
    }

    /** @param array<string, float> $cache */
    private function totalDibayarBulan(int $userId, int $bulan, int $tahun, array &$cache): float
    {
        $key = $userId.'|'.$bulan.'|'.$tahun;
        if (isset($cache[$key])) {
            return static::floatVal($cache[$key]);
        }

        $total = 0.0;
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_pembayaran_denda')) {
                $rows = $db->table('absensi_pembayaran_denda')
                    ->select('nominal_bayar', 'total_denda')
                    ->where('user_id', $userId)
                    ->where('bulan', $bulan)
                    ->where('tahun', $tahun)
                    ->where('status', '!=', 'batal')
                    ->get();
                foreach ($rows as $r) {
                    $nominal = static::floatVal($r->nominal_bayar ?? 0);
                    if ($nominal <= 0) {
                        $nominal = static::floatVal($r->total_denda ?? 0);
                    }
                    $total += $nominal;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[totalDibayarBulan] '.$e->getMessage());
        }

        return $cache[$key] = $total;
    }

    /**
     * Angkat klaim izin pulang awal 'pending' yang tidak lagi relevan karena
     * hasil hitung ulang menyatakan baris bukan pulang awal (jam dikoreksi
     * atau jadwal berubah). Tanpa ini klaimnya menggantung di halaman
     * verifikasi: approve/reject menolak baris non-EARLY, jadi tidak ada
     * jalan membersihkannya.
     *
     * Hanya 'pending' yang dibersihkan — keputusan approved/rejected
     * dibiarkan sebagai histori. $update tanpa key 'status_pulang' berarti
     * jalur tidak menilai ulang pulang, jadi klaim tidak disentuh.
     *
     * @param  array<string,mixed>  $update
     * @param  object|array<string,mixed>|null  $row
     * @return array<string,mixed>
     */
    private function clearIzinPulangPendingYatim(array $update, $row, ?bool $punyaKolom = null): array
    {
        if (! array_key_exists('status_pulang', $update)) {
            return $update;
        }
        if (($update['status_pulang'] ?? null) === 'EARLY' && static::intVal($update['pulang_cepat_menit'] ?? 0) > 0) {
            return $update;
        }
        if ($row === null) {
            return $update;
        }
        $stLama = is_array($row)
            ? strtolower(trim(static::strVal($row['izin_pulang_status'] ?? '')))
            : strtolower(trim(static::strVal($row->izin_pulang_status ?? '')));
        if ($stLama !== 'pending') {
            return $update;
        }
        $punyaKolom ??= Schema::hasTable('absensi_harian')
            && Schema::hasColumn('absensi_harian', 'izin_pulang_status');
        if (! $punyaKolom) {
            return $update;
        }

        $update['izin_pulang_status'] = null;
        $update['izin_pulang_keterangan'] = null;
        $update['izin_pulang_decided_at'] = null;

        return $update;
    }
}
