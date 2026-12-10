<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\DashboardModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deteksi dan gerbang akses kepala sekolah untuk endpoint guru.
 */
trait KepsekAccessHelpers
{
    private function isGuruKepalaSekolah(): bool
    {
        if (! $this->inGroup('guru')) {
            return false;
        }

        $userId = auth()->id();
        if (! $userId) {
            return false;
        }

        $db = null;
        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            $db = null;
        }

        if (! $db) {
            return false;
        }

        try {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'tugas_tambahan')) {
                $row = $db->table('users')
                    ->select('tugas_tambahan')
                    ->where('id', $userId)
                    ->first();
                if ($row && isset($row->tugas_tambahan) && strtolower(trim(static::strVal($row->tugas_tambahan))) === 'kepala sekolah') {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            if (Schema::hasTable('master_guru') && Schema::hasColumn('master_guru', 'tugas_tambahan')) {
                $row = $db->table('master_guru')
                    ->select('tugas_tambahan')
                    ->where('id_user', $userId)
                    ->first();
                if ($row && isset($row->tugas_tambahan) && strtolower(trim(static::strVal($row->tugas_tambahan))) === 'kepala sekolah') {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            if (Schema::hasTable('master_guru') && Schema::hasTable('jabatan_guru') && Schema::hasTable('level_guru')) {
                $row = $db->table('master_guru as a')
                    ->select('lg.level as jabatan')
                    ->leftJoin('jabatan_guru as jg', 'jg.id_guru', '=', 'a.id_guru')
                    ->leftJoin('level_guru as lg', 'lg.id_level', '=', 'jg.id_jabatan')
                    ->where('a.id_user', $userId)
                    ->first();
                $jabatan = strtolower(trim(static::strVal($row->jabatan ?? '')));
                if ($jabatan !== '' && (str_contains($jabatan, 'kepala sekolah') || str_contains($jabatan, 'kepsek'))) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $dashboardModel = new DashboardModel;
            $globalSetting = $this->getSettingRow();
            $kepsekNama = strtolower(trim(static::strVal($globalSetting->kepsek ?? '')));
            if ($kepsekNama !== '' && Schema::hasTable('master_guru')) {
                $guru = $db->table('master_guru')->select('nama_guru')->where('id_user', $userId)->first();
                $namaGuru = strtolower(trim(static::strVal($guru->nama_guru ?? '')));
                if ($namaGuru !== '' && $namaGuru === $kepsekNama) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        return false;
    }

    private function ensureKepsekAccess(): mixed
    {
        if (! $this->inGroup('guru')) {
            // Endpoint kepsek ada yang JSON (AJAX): jangan balas redirect HTML.
            if ($this->request->ajax() || strpos((string) $this->request->header('Accept'), 'application/json') !== false) {
                return $this->respond(false, 'Akses ditolak', null, null, 403);
            }

            return redirect()->to('auth');
        }
        if (! $this->isGuruKepalaSekolah()) {
            if ($this->request->ajax() || strpos((string) $this->request->header('Accept'), 'application/json') !== false) {
                return $this->respond(false, 'Akses ditolak', null, null, 403);
            }

            return redirect()->to('presensi/notif')->with('error', 'Akses ditolak');
        }

        return null;
    }
}
