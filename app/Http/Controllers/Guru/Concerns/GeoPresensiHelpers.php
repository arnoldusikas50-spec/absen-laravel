<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Services\AttendancePolicy;

/**
 * Validasi koordinat, deteksi mock location, hari libur, dan error kunci duplikat untuk presensi guru.
 */
trait GeoPresensiHelpers
{
    private function isValidCoordinate(float $lat, float $lng): bool
    {
        if ($lat === 0.0 && $lng === 0.0) {
            return false;
        }
        if ($lat < -90 || $lat > 90) {
            return false;
        }
        if ($lng < -180 || $lng > 180) {
            return false;
        }

        return true;
    }

    /**
     * Deteksi pola mock location.
     * Return: ['is_mock' => 0|1, 'strong' => bool]
     *
     * @return array{is_mock: int, strong: bool}
     *                                           - strong=true (accuracy 0/1/5, koordinat dev, pola .0000) → tolak langsung.
     *                                           - accuracy >100m → lemah, hanya ditandai untuk verifikasi admin.
     */
    private function detectMockLocation(float $lat, float $lng, float $accuracy): array
    {
        // Sinyal kuat pola aplikasi Fake GPS
        if ($accuracy == 0 || $accuracy == 1 || $accuracy == 5) {
            return ['is_mock' => 1, 'strong' => true];
        }
        $latStr = static::strVal($lat);
        $lngStr = static::strVal($lng);
        if (preg_match('/\.0{4,}$/', $latStr) || preg_match('/\.0{4,}$/', $lngStr)) {
            return ['is_mock' => 1, 'strong' => true];
        }
        // Koordinat dev yang umum dipakai emulator/mock
        if (abs($lat - (-6.175110)) < 0.0001 && abs($lng - 106.865036) < 0.0001) {
            return ['is_mock' => 1, 'strong' => true];
        }
        // Akurasi rendah: mencurigakan tapi bisa terjadi di dalam gedung
        if ($accuracy > 100) {
            return ['is_mock' => 1, 'strong' => false];
        }

        return ['is_mock' => 0, 'strong' => false];
    }

    /**
     * True bila exception adalah pelanggaran UNIQUE KEY (MySQL 1062).
     */
    private function isDuplicateKeyError(\Throwable $e): bool
    {
        if ((int) $e->getCode() === 1062) {
            return true;
        }

        return stripos($e->getMessage(), 'uplicate') !== false;
    }

    /**
     * Pesan penolakan bila tanggal ini libur, atau null bila hari kerja.
     * Sumber libur: absensi_setting.hari_libur_mingguan (ternormalisasi),
     * absensi_jadwal_kerja.is_libur, dan absensi_hari_libur — lewat
     * AttendancePolicy supaya sama dengan jalur siswa, rekap, dan cron.
     */
    private function checkIsHoliday(string $date): ?string
    {
        if (! AttendancePolicy::isLibur($date)) {
            return null;
        }

        if (AttendancePolicy::isLiburNasional($date)) {
            $ket = AttendancePolicy::liburNasional()[$date] ?? '';

            return 'Hari ini libur: '.($ket !== '' ? $ket : 'hari libur');
        }

        $jadwal = AttendancePolicy::jadwalKerja()[AttendancePolicy::isoHari($date)] ?? null;
        if ($jadwal !== null && static::intVal($jadwal->is_libur ?? 0) === 1) {
            return 'Hari ini libur sesuai Jadwal Kerja GTK.';
        }

        return 'Hari ini adalah hari libur mingguan ('
            .AttendancePolicy::namaHariId($date).').';
    }
}
