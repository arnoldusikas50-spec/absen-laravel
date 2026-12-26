<?php

namespace App\Http\Controllers\Guru\Concerns;

/**
 * Nilai default pengaturan presensi bila baris absensi_setting belum ada.
 */
trait AttendanceSettingsHelper
{
    private function getDefaultSettings(): object
    {
        return (object) [
            'nama_sekolah' => 'Absensi App',
            'logo_kiri' => null,
            'foto_wajib' => 0,
            'jam_masuk' => '07:30:00',
            'jam_pulang' => '15:00:00',
            'hari_libur_mingguan' => 'Sun',
            'radius_meter' => 100,
            'denda_tier_1' => 100,
            'denda_tier_2' => 200,
            'denda_tier_3' => 500,
            'denda_alpha_per_hari' => 5000,
            'point_tier_1' => 1,
            'point_tier_2' => 2,
            'point_tier_3' => 5,
            'reward_cap_menit' => 30,
            'reward_point_tier_1' => 1,
            'reward_point_tier_2' => 1,
            'reward_point_tier_3' => 2,
            // Selaras dengan default kolom absensi_setting dan checkbox di
            // halaman Pengaturan, supaya UI dan penegakan tidak berbeda.
            'wajib_jurnal_sebelum_pulang' => 1,
            // Opt-in: jurnal harus divalidasi piket dulu sebelum boleh pulang.
            'wajib_jurnal_tervalidasi_sebelum_pulang' => 0,
            // Opt-in: guru piket wajib menutup tugas piket sebelum boleh pulang.
            'wajib_piket_sebelum_pulang' => 0,
            'piket_mode_sanksi' => 'blokir',
        ];
    }
}
