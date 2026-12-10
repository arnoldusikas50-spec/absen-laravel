<?php

namespace App\Support\Attendance;

use App\Services\AttendancePolicy;

/**
 * Tafsir sel rekap presensi harian (dipindah dari
 * app/Helpers/attendance_helper.php). Dipakai layar HTML, Excel, PDF,
 * serta service surat/denda agar semua konsumen menafsir status sama.
 */
class Rekap
{
    /**
     * Ambil bagian jam dari kolom TIME/DATETIME ('' bila kosong/tidak valid).
     */
    public static function time(mixed $value): string
    {
        $value = trim(is_scalar($value) ? (string) $value : '');
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return '';
        }
        if (preg_match('/(\d{2}):(\d{2})(?::(\d{2}))?/', $value, $m) === 1) {
            return $m[1].':'.$m[2].':'.($m[3] ?? '00');
        }

        return '';
    }

    /**
     * Apakah presensi kelas ini benar-benar tercatat pada tanggal itu?
     *
     * `$peta` adalah [id_kelas => [Y-m-d => true]] yang dibangun dari baris
     * presensi satu bulan. Kelas yang tidak diketahui (siswa di luar roster
     * berjalan) jatuh ke penanda sekolah: bila ada satu baris pun hari itu,
     * berarti ada yang mencatat.
     */
    /** @param  array<array-key, array<string, bool>>  $peta */
    public static function hariTercatat(array $peta, string $tgl, ?int $idKelas): bool
    {
        if ($idKelas !== null && $idKelas > 0) {
            return isset($peta[$idKelas][$tgl]);
        }

        foreach ($peta as $hari) {
            if (isset($hari[$tgl])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tentukan isi satu sel rekap presensi bulanan siswa.
     *
     * Modul penulis presensi memakai variasi status berbeda (HADIR,
     * HADIR TELAT, TERLAMBAT, ALPA, ALPHA, IJIN, ...) dan baris lama bisa
     * tanpa status. Fungsi ini menjadi satu sumber tafsir untuk tabel HTML,
     * Excel, dan PDF agar ketiganya tidak lagi berbeda pendapat.
     *
     * presensi hari itu memang dijalankan untuk kelas ini? Bila kelas tidak
     * punya SATU pun baris pada tanggal itu, yang terjadi adalah absensi yang
     * belum dicatat, bukan seluruh kelas membolos: selnya jadi 'no_data',
     * bukan alpha. Surat panggilan orang tua dan denda siswa memakai tafsir
     * yang sama supaya tidak ada yang menagih atau memanggil orang tua dari
     * hari yang datanya memang belum masuk.
     *
     * @return array{state:string, time_in:string, time_out:string}
     *                                                              state: holiday|off|present|late|sakit|izin|bdr_scheduled|bdr_outside|alpha|no_data|future
     */
    public static function dayCell(
        ?object $rec,
        string $dateStr,
        bool $isWeeklyHoliday,
        bool $isHoliday,
        bool $isBdrScheduled,
        string $jamBatasMasuk,
        ?string $today = null,
        bool $adaDataHariIni = true
    ): array {
        $today ??= date('Y-m-d');

        if ($isHoliday) {
            return ['state' => 'holiday', 'time_in' => '', 'time_out' => ''];
        }
        if ($isWeeklyHoliday) {
            return ['state' => 'off', 'time_in' => '', 'time_out' => ''];
        }

        $timeIn = self::time($rec->jam_masuk ?? null);
        $timeOut = self::time($rec->jam_keluar ?? null);
        $past = $dateStr <= $today;

        if ($rec === null) {
            if ($isBdrScheduled) {
                return ['state' => 'bdr_scheduled', 'time_in' => '', 'time_out' => ''];
            }
            if (! $past) {
                return ['state' => 'future', 'time_in' => '', 'time_out' => ''];
            }
            if (! $adaDataHariIni) {
                return ['state' => 'no_data', 'time_in' => '', 'time_out' => ''];
            }

            return ['state' => 'alpha', 'time_in' => '', 'time_out' => ''];
        }

        $status = strtoupper(trim((string) ($rec->status ?? '')));
        $status = str_replace([' ', '-'], '_', $status);

        $hadir = ['HADIR', 'HADIR_TELAT', 'TERLAMBAT', 'TELAT', 'LATE', 'ONTIME'];
        $sakit = ['SAKIT'];
        $izin = ['IZIN', 'IJIN', 'CUTI'];
        $alpha = ['ALPA', 'ALPHA'];
        $bdr = ['BDR'];

        if (in_array($status, $alpha, true)) {
            // Jadwal BDR menang: siswa tidak masuk karena belajar dari rumah.
            return $isBdrScheduled
                ? ['state' => 'bdr_scheduled', 'time_in' => '', 'time_out' => '']
                : ['state' => 'alpha', 'time_in' => '', 'time_out' => ''];
        }

        if (in_array($status, $bdr, true)) {
            return [
                'state' => $isBdrScheduled ? 'bdr_scheduled' : 'bdr_outside',
                'time_in' => $timeIn,
                'time_out' => $timeOut,
            ];
        }

        if (in_array($status, $sakit, true)) {
            return ['state' => 'sakit', 'time_in' => '', 'time_out' => ''];
        }

        if (in_array($status, $izin, true)) {
            return ['state' => 'izin', 'time_in' => '', 'time_out' => ''];
        }

        $late = in_array($status, ['HADIR_TELAT', 'TERLAMBAT', 'TELAT', 'LATE'], true);
        // Perbandingan detik penuh, memakai ambang baku AttendancePolicy
        // (batas inklusif sampai detik ke-59). Sebelumnya pemotongan menit
        // (substr 0,5) membuat '07:30:59' terlihat tepat waktu di rekap mentre
        // layar lain menyebutnya telat.
        if ($timeIn !== '') {
            $tsIn = AttendancePolicy::waktuKeTs($dateStr, $timeIn);
            $tsBatas = AttendancePolicy::batasTsDariLabel($dateStr, $jamBatasMasuk);
            if ($tsIn !== null && $tsBatas !== null && $tsIn > $tsBatas) {
                $late = true;
            }
        }

        // Status tak dikenal tetap dianggap hadir bila ada jam masuk.
        if (in_array($status, $hadir, true) || $timeIn !== '') {
            return [
                'state' => $late ? 'late' : 'present',
                'time_in' => $timeIn,
                'time_out' => $timeOut,
            ];
        }

        if ($isBdrScheduled) {
            return ['state' => 'bdr_scheduled', 'time_in' => '', 'time_out' => ''];
        }

        return ['state' => $past ? 'alpha' : 'future', 'time_in' => '', 'time_out' => ''];
    }

    /**
     * Tentukan apakah sel rekap harian siswa terhitung bolos:
     * hadir fisik (present/late dengan jam masuk terisi), tidak ada jam keluar,
     * dan hari tersebut sudah tertutup (tanggal lewat, atau hari ini sudah ditandai pulang_tidak_tercatat).
     */
    /** @param  array<string, mixed>  $cell */
    public static function isBolos(?object $rec, array $cell, string $dateStr, ?string $today = null): bool
    {
        $state = $cell['state'] ?? '';
        if ($state !== 'present' && $state !== 'late') {
            return false;
        }
        if (($cell['time_in'] ?? '') === '' || ($cell['time_out'] ?? '') !== '') {
            return false;
        }

        $today ??= date('Y-m-d');
        if ($dateStr < $today) {
            return true;
        }
        if ($dateStr > $today) {
            return false;
        }

        return (int) ($rec->pulang_tidak_tercatat ?? 0) === 1;
    }
}
