<?php

namespace App\Support\Attendance;

/**
 * Helper tanggal berbahasa Indonesia untuk tampilan (dipindah dari
 * app/Helpers/init_helper.php).
 */
class IndonesianDate
{
    /**
     * Singkatan hari/bulan Inggris -> Indonesia (Mon->Senin, May->Mei, dst).
     */
    public static function singkatTanggal(string $str): string
    {
        $str = str_replace('Jan', 'Jan', $str);
        $str = str_replace('Feb', 'Feb', $str);
        $str = str_replace('Mar', 'Mar', $str);
        $str = str_replace('Apr', 'Apr', $str);
        $str = str_replace('May', 'Mei', $str);
        $str = str_replace('Jun', 'Jun', $str);
        $str = str_replace('Jul', 'Jul', $str);
        $str = str_replace('Aug', 'Agt', $str);
        $str = str_replace('Sep', 'Sep', $str);
        $str = str_replace('Oct', 'Okt', $str);
        $str = str_replace('Nov', 'Nov', $str);
        $str = str_replace('Dec', 'Des', $str);
        $str = str_replace('Mon', 'Senin', $str);
        $str = str_replace('Tue', 'Selasa', $str);
        $str = str_replace('Wed', 'Rabu', $str);
        $str = str_replace('Thu', 'Kamis', $str);
        $str = str_replace('Fri', 'Jumat', $str);
        $str = str_replace('Sat', 'Sabtu', $str);
        $str = str_replace('Sun', 'Minggu', $str);

        return $str;
    }

    /**
     * Convert English date format to Indonesian.
     * Translates day names (Mon, Tue, etc.) and month names (Jan, Feb, etc.)
     * to their Indonesian equivalents.
     */
    public static function buatTanggal(string $str): string
    {
        // Translate months
        $str = str_replace('January', 'Januari', $str);
        $str = str_replace('February', 'Februari', $str);
        $str = str_replace('March', 'Maret', $str);
        $str = str_replace('April', 'April', $str);
        $str = str_replace('May', 'Mei', $str);
        $str = str_replace('June', 'Juni', $str);
        $str = str_replace('July', 'Juli', $str);
        $str = str_replace('August', 'Agustus', $str);
        $str = str_replace('September', 'September', $str);
        $str = str_replace('October', 'Oktober', $str);
        $str = str_replace('November', 'November', $str);
        $str = str_replace('December', 'Desember', $str);

        // Translate short months
        $str = str_replace('Jan', 'Jan', $str);
        $str = str_replace('Feb', 'Feb', $str);
        $str = str_replace('Mar', 'Mar', $str);
        $str = str_replace('Apr', 'Apr', $str);
        $str = str_replace('Jun', 'Jun', $str);
        $str = str_replace('Jul', 'Jul', $str);
        $str = str_replace('Aug', 'Agt', $str);
        $str = str_replace('Sep', 'Sep', $str);
        $str = str_replace('Oct', 'Okt', $str);
        $str = str_replace('Nov', 'Nov', $str);
        $str = str_replace('Dec', 'Des', $str);

        // Translate days
        $str = str_replace('Monday', 'Senin', $str);
        $str = str_replace('Tuesday', 'Selasa', $str);
        $str = str_replace('Wednesday', 'Rabu', $str);
        $str = str_replace('Thursday', 'Kamis', $str);
        $str = str_replace('Friday', 'Jumat', $str);
        $str = str_replace('Saturday', 'Sabtu', $str);
        $str = str_replace('Sunday', 'Minggu', $str);

        // Translate short days
        $str = str_replace('Mon', 'Sen', $str);
        $str = str_replace('Tue', 'Sel', $str);
        $str = str_replace('Wed', 'Rab', $str);
        $str = str_replace('Thu', 'Kam', $str);
        $str = str_replace('Fri', 'Jum', $str);
        $str = str_replace('Sat', 'Sab', $str);
        $str = str_replace('Sun', 'Min', $str);

        return $str;
    }
}
