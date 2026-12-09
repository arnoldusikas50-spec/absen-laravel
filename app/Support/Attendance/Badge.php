<?php

namespace App\Support\Attendance;

/**
 * Render badge HTML untuk status & rekap presensi (dipindah dari
 * app/Helpers/attendance_helper.php).
 */
class Badge
{
    /**
     * Render badge HTML untuk status presensi.
     *
     * @param  string  $status  Status masuk (ONTIME, LATE, IJIN, SAKIT, ALPHA, DINAS_APPROVED, dll)
     * @return string HTML badge
     */
    public static function statusBadge(string $status): string
    {
        $status = strtoupper(trim($status));
        $map = [
            'ONTIME' => ['bg-success', 'HADIR'],
            'LATE' => ['bg-warning text-dark', 'TERLAMBAT'],
            'IJIN' => ['bg-primary', 'IZIN'],
            'IZIN' => ['bg-primary', 'IZIN'],
            'SAKIT' => ['bg-info', 'SAKIT'],
            'CUTI' => ['bg-secondary', 'CUTI'],
            'ALPHA' => ['bg-danger', 'ALPHA'],
            'DINAS_PENDING' => ['bg-warning text-dark', 'DINAS (PENDING)'],
            'DINAS_APPROVED' => ['bg-primary', 'DINAS'],
            'DINAS_REJECTED' => ['bg-danger', 'DINAS (DITOLAK)'],
            'EARLY' => ['bg-warning text-dark', 'PULANG AWAL'],
        ];
        [$cls, $label] = $map[$status] ?? ['bg-secondary', $status ?: '-'];

        return '<span class="badge '.$cls.'">'.e($label).'</span>';
    }

    /**
     * Render badge persentase kehadiran dengan warna sesuai threshold.
     *
     * @param  float  $persen  Persentase kehadiran (0–100)
     * @param  float  $minPersen  Threshold minimum (default 90)
     * @return string HTML badge
     */
    public static function persenBadge(float $persen, float $minPersen = 90.0): string
    {
        if ($persen >= $minPersen) {
            $cls = 'bg-success';
        } elseif ($persen >= $minPersen - 10) {
            $cls = 'bg-warning text-dark';
        } else {
            $cls = 'bg-danger';
        }

        return '<span class="badge '.$cls.'">'.number_format($persen, 1).'%</span>';
    }

    /**
     * Render badge kelayakan semester.
     *
     * @param  string  $status  'layak' | 'perhatian' | 'tidak_layak'
     * @return string HTML badge
     */
    public static function kelayakanBadge(string $status): string
    {
        $map = [
            'layak' => ['bg-success', 'Layak'],
            'perhatian' => ['bg-warning text-dark', 'Perhatian'],
            'tidak_layak' => ['bg-danger', 'Tidak Layak'],
        ];
        [$cls, $label] = $map[$status] ?? ['bg-secondary', '-'];

        return '<span class="badge '.$cls.'">'.$label.'</span>';
    }

    /**
     * Format menit ke string human-readable.
     * Contoh: 75 → "1j 15m", 45 → "45m"
     */
    public static function formatMenit(int $menit): string
    {
        if ($menit <= 0) {
            return '-';
        }
        if ($menit < 60) {
            return $menit.'m';
        }
        $jam = intdiv($menit, 60);
        $sisa = $menit % 60;

        return $jam.'j'.($sisa > 0 ? ' '.$sisa.'m' : '');
    }
}
