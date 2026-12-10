<?php

namespace App\Support;

/**
 * Format ukuran byte (dipindah dari app/Helpers/init_helper.php).
 */
class ByteSize
{
    /**
     * Ubah jumlah byte menjadi format ukuran yang mudah dibaca
     * (mis. 5624 → "5.49 KB"). Non-numerik mengembalikan null.
     */
    public static function format(mixed $num, int $precision = 1): ?string
    {
        if ($num === '' || $num === null) {
            return '';
        }
        if (! is_numeric($num)) {
            return null;
        }

        $suffix = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
        $num = (float) $num;

        $i = 0;
        while ($num >= 1024.0 && $i < count($suffix) - 1) {
            $num /= 1024.0;
            $i++;
        }

        $formatted = $precision > 0
            ? number_format(round($num, $precision), $precision)
            : number_format($num);

        return $formatted.' '.$suffix[$i];
    }
}
