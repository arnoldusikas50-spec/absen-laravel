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

    /**
     * Jarak efektif untuk keputusan geofence: jarak titik ke pusat dikurangi
     * radius akurasi GPS yang dilaporkan perangkat. GPS dengan akurasi
     * ratusan meter tidak boleh gagal hanya karena titiknya bergeser,
     * tetapi juga tidak boleh lolos dari jauh hanya karena akurasinya
     * dilaporkan besar — pemanggil tetap menolak akurasi >1000 m.
     */
    public static function effectiveDistanceMeter(float $distance, float $accuracy = 0.0): float
    {
        return max(0.0, $distance - max(0.0, $accuracy));
    }

    /** Uji "di dalam radius" dengan koreksi akurasi GPS. */
    public static function withinRadius(float $lat1, float $lng1, float $lat2, float $lng2, float $radius, float $accuracy = 0.0): bool
    {
        $distance = self::distanceMeter($lat1, $lng1, $lat2, $lng2);

        return self::effectiveDistanceMeter($distance, $accuracy) <= $radius;
    }
}
