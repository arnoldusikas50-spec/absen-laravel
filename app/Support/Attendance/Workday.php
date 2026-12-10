<?php

namespace App\Support\Attendance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Logika hari kerja/libur, rekap harian, dan tahun arsip presensi.
 *
 * Dipindah dari app/Helpers/attendance_helper.php — nama method mengikuti
 * fungsi global lama (isWeeklyHoliday -> attendance_is_weekly_holiday, dst).
 */
class Workday
{
    /**
     * Sumber kebenaran tunggal untuk "hari-weekday ini libur atau tidak".
     *
     * Dulu ada dua sumber terpisah (absensi_jadwal_kerja.is_libur dan
     * absensi_setting.hari_libur_mingguan) yang dibaca tidak konsisten oleh
     * hampir setiap layar, sehingga satu hari bisa dianggap libur di satu
     * tempat dan hari kerja di tempat lain. Keduanya kini digabung: status
     * libur hidup di absensi_jadwal_kerja, dan hari_libur_mingguan hanya
     * kolom turunan yang selalu disinkronkan saat jadwal disimpan.
     *
     * Fungsi ini tetap menerima keduanya dan memakai OR, sehingga data lama
     * yang belum tersinkron tidak pernah membuat seseorang tiba-tiba kena
     * alpha atau surat teguran.
     *
     * @param  string  $dayEn  Nama hari 3 huruf (Mon, Tue, Sun)
     * @param  int  $dayNumISO  1=Senin .. 7=Minggu
     * @param  array<array-key, mixed>  $jadwalKerja  Map [hari_iso => object|array{is_libur}]
     * @param  string[]  $hariLibur  Array nama hari dari setting
     */
    public static function isWeeklyHoliday(
        string $dayEn,
        int $dayNumISO,
        array $jadwalKerja = [],
        array $hariLibur = []
    ): bool {
        $hariLibur = array_map(
            static fn ($d) => ucfirst(strtolower(trim((string) $d))),
            $hariLibur
        );
        if (in_array(ucfirst(strtolower($dayEn)), $hariLibur, true)) {
            return true;
        }
        if (isset($jadwalKerja[$dayNumISO])) {
            $row = $jadwalKerja[$dayNumISO];
            $flag = is_array($row) ? ($row['is_libur'] ?? 0) : (is_object($row) ? ($row->is_libur ?? 0) : 0);
            if ((int) $flag === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hari libur lengkap: mingguan (gabungan) + nasional per tanggal.
     *
     * @param  string  $date  Y-m-d
     * @param  array<array-key, mixed>  $jadwalKerja  Map [hari_iso => object{is_libur}]
     * @param  string[]  $hariLibur  Array nama hari dari setting
     * @param  array<string, bool>  $nationalHols  Array tanggal ['Y-m-d' => true]
     */
    public static function isHolidayDate(
        string $date,
        array $jadwalKerja = [],
        array $hariLibur = [],
        array $nationalHols = []
    ): bool {
        $dayEn = date('D', (strtotime($date) ?: time()));
        $dayNumISO = (int) date('N', (strtotime($date) ?: time()));
        if (self::isWeeklyHoliday($dayEn, $dayNumISO, $jadwalKerja, $hariLibur)) {
            return true;
        }

        return isset($nationalHols[$date]);
    }

    /**
     * Daftar nama hari (Mon..Sun) yang berstatus libur, untuk ditampilkan
     * di /settings sebagai ringkasan hasil gabung.
     *
     * @param  array<array-key, mixed>  $jadwalKerja
     * @param  string[]  $hariLibur
     * @return string[]
     */
    public static function holidayDayNames(array $jadwalKerja = [], array $hariLibur = []): array
    {
        $nama = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $out = [];
        foreach ($nama as $iso => $en) {
            if (self::isWeeklyHoliday($en, $iso, $jadwalKerja, $hariLibur)) {
                $out[] = $en;
            }
        }

        return $out;
    }

    /**
     * Cek apakah tanggal adalah hari kerja.
     * Memperhitungkan jadwal mingguan dan hari libur nasional.
     *
     * @param  string  $date  Format Y-m-d
     * @param  string[]  $hariLibur  Array nama hari ['Sun','Sat'] (dari setting)
     * @param  array<string, bool>  $nationalHols  Array tanggal ['Y-m-d' => true]
     * @param  array<array-key, mixed>  $jadwalKerja  Map [hari_iso => object{is_libur}]
     */
    public static function isWorkday(
        string $date,
        array $hariLibur = ['Sun'],
        array $nationalHols = [],
        array $jadwalKerja = []
    ): bool {
        return ! self::isHolidayDate($date, $jadwalKerja, $hariLibur, $nationalHols);
    }

    /**
     * Hitung jumlah hari kerja efektif dalam rentang tanggal.
     *
     * @param  string  $startDate  Y-m-d
     * @param  string  $endDate  Y-m-d
     * @param  string[]  $hariLibur
     * @param  array<string, bool>  $nationalHols
     * @param  array<array-key, mixed>  $jadwalKerja
     */
    public static function countEffectiveDays(
        string $startDate,
        string $endDate,
        array $hariLibur = ['Sun'],
        array $nationalHols = [],
        array $jadwalKerja = []
    ): int {
        $count = 0;
        $current = strtotime($startDate) ?: time();
        $end = strtotime($endDate) ?: time();

        while ($current <= $end) {
            $dateStr = date('Y-m-d', $current);
            if (self::isWorkday($dateStr, $hariLibur, $nationalHols, $jadwalKerja)) {
                $count++;
            }
            $current = strtotime('+1 day', $current) ?: $current + 86400;
        }

        return $count;
    }

    /**
     * Tahun kalender paling awal yang masih punya baris presensi.
     *
     * Batas bawah tetap (mis. 2020) akan mengunci data lama di belakang:
     * ketika tahun berjalan menjauh, data tahun pertama tidak lagi bisa
     * dibuka dari UI walau barisnya tetap utuh di database. Dropdown rekap
     * dan validasi controller memakai nilai ini agar arsip multi-tahun
     * tetap terjangkau. MIN(tgl) memakai indeks kolom tgl, bukan scan tabel.
     */
    public static function tahunTertua(): int
    {
        static $tahun = null;
        if ($tahun !== null) {
            return $tahun;
        }

        $tahun = (int) date('Y');
        try {
            $terlama = 0;
            foreach (['presensi_siswa', 'absensi_harian'] as $tabel) {
                if (! Schema::hasTable($tabel)) {
                    continue;
                }
                $tgl = DB::table($tabel)->min('tgl');
                if ($tgl) {
                    $y = (int) substr(is_scalar($tgl) ? (string) $tgl : '', 0, 4);
                    if ($y > 0 && ($terlama === 0 || $y < $terlama)) {
                        $terlama = $y;
                    }
                }
            }
            if ($terlama > 0) {
                $tahun = $terlama;
            }
        } catch (\Throwable $e) {
            Log::error('[Workday::tahunTertua] '.$e->getMessage());
        }

        return $tahun;
    }
}
