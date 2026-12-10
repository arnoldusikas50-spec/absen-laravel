<?php

namespace App\Services;

use App\Models\DashboardModel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deteksi akun Kepala Sekolah (dipindah dari app/Helpers/init_helper.php).
 */
class KepsekService
{
    /**
     * Deteksi akun Kepala Sekolah. Sumber berlapis mengikuti
     * PresensiSiswaQr::isKepalaSekolah agar hak akses konsisten:
     * role/grup, tugas tambahan, jabatan struktural, lalu kecocokan
     * nama/NIP dengan profil sekolah.
     */
    public static function check(?int $userId = null): bool
    {
        $currentUser = auth()->user();
        $currentIdRaw = $currentUser?->getAuthIdentifier();
        $userId = $userId ?? (is_numeric($currentIdRaw) ? (int) $currentIdRaw : 0);
        if ($userId <= 0) {
            return false;
        }

        static $cache = [];
        if (array_key_exists($userId, $cache)) {
            return $cache[$userId];
        }

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            return $cache[$userId] = false;
        }

        $target = $currentUser !== null && is_numeric($currentUser->getAuthIdentifier()) && (int) $currentUser->getAuthIdentifier() === $userId
            ? $currentUser
            : User::query()->find($userId);
        $roleName = $target instanceof User ? strtolower((string) ($target->role_name ?? '')) : '';
        if (in_array($roleName, ['kepsek', 'kepala sekolah', 'kepala_sekolah'], true)) {
            return $cache[$userId] = true;
        }

        $containsKepsek = static function (?string $v): bool {
            $v = strtolower(trim((string) $v));

            return $v !== '' && (str_contains($v, 'kepala sekolah') || str_contains($v, 'kepsek'));
        };

        // 1. users.tugas_tambahan
        try {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'tugas_tambahan')) {
                $row = DB::table('users')->select('tugas_tambahan')->where('id', $userId)->first();
                if ($row && $containsKepsek($row->tugas_tambahan ?? null)) {
                    return $cache[$userId] = true;
                }
            }
        } catch (\Throwable $e) {
        }

        // 2. master_guru.tugas_tambahan / tgs_tambahan
        $guruRow = null;
        try {
            if (Schema::hasTable('master_guru')) {
                $cols = ['id_guru', 'nama_guru', 'nip'];
                if (Schema::hasColumn('master_guru', 'tugas_tambahan')) {
                    $cols[] = 'tugas_tambahan';
                }
                if (Schema::hasColumn('master_guru', 'tgs_tambahan')) {
                    $cols[] = 'tgs_tambahan';
                }
                $guruRow = DB::table('master_guru')->select($cols)->where('id_user', $userId)->first();
                if ($guruRow) {
                    if ($containsKepsek($guruRow->tugas_tambahan ?? null) || $containsKepsek($guruRow->tgs_tambahan ?? null)) {
                        return $cache[$userId] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        // 3. Jabatan struktural (id_jabatan = 1 atau level mengandung kepsek)
        try {
            if (Schema::hasTable('jabatan_guru') && $guruRow && ! empty($guruRow->id_guru)) {
                $jg = DB::table('jabatan_guru')->select('id_jabatan')
                    ->where('id_guru', (int) $guruRow->id_guru)->get();
                foreach ($jg as $r) {
                    if ((int) ($r->id_jabatan ?? 0) === 1) {
                        return $cache[$userId] = true;
                    }
                }
            }
            if (Schema::hasTable('master_guru') && Schema::hasTable('jabatan_guru') && Schema::hasTable('level_guru')) {
                $row = DB::table('master_guru as a')
                    ->select('lg.level as jabatan')
                    ->leftJoin('jabatan_guru as jg', 'jg.id_guru', '=', 'a.id_guru')
                    ->leftJoin('level_guru as lg', 'lg.id_level', '=', 'jg.id_jabatan')
                    ->where('a.id_user', $userId)
                    ->first();
                if ($row && $containsKepsek($row->jabatan ?? null)) {
                    return $cache[$userId] = true;
                }
            }
        } catch (\Throwable $e) {
        }

        // 4. Kecocokan nama / NIP dengan profil sekolah
        try {
            if ($guruRow) {
                $setting = (new DashboardModel)->getSetting();
                $kepsekNama = strtolower(trim((string) ($setting->kepsek ?? '')));
                $kepsekNip = trim((string) ($setting->nip ?? ''));
                $namaGuru = strtolower(trim((string) ($guruRow->nama_guru ?? '')));
                // Persis sama — BUKAN saling-mengandung: nama guru yang
                // kebetulan substring dari nama kepsek (atau sebaliknya)
                // bukan kepala sekolah.
                if ($kepsekNama !== '' && $namaGuru !== '' && $namaGuru === $kepsekNama) {
                    return $cache[$userId] = true;
                }
                $guruNip = trim((string) ($guruRow->nip ?? ''));
                if ($kepsekNip !== '' && $guruNip !== '' && $guruNip === $kepsekNip) {
                    return $cache[$userId] = true;
                }
            }
        } catch (\Throwable $e) {
        }

        return $cache[$userId] = false;
    }
}
