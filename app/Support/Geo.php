<?php

namespace App\Support;

/**
 * Utilitas geospasial (dipindah dari app/Helpers/attendance_helper.php).
 */
class Geo
{
    /**
     * Hitung jarak dalam meter antara dua titik koordinat (Haversine).
     */
    public static function distanceMeter(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }
}
