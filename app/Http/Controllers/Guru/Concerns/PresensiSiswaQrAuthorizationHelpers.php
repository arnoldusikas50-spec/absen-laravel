<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait PresensiSiswaQrAuthorizationHelpers
{
    public function checkAuthorization(): array
    {
        if (! $this->isLoggedIn()) {
            return [
                'authorized' => false,
                'is_admin' => false,
                'is_kepsek' => false,
                'is_piket' => false,
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => null,
                'guru' => null,
                'reason' => 'unauthenticated',
                'message' => 'Silakan login terlebih dahulu untuk mengakses menu ini.',
            ];
        }

        $user = $this->getUser();
        if (! $user) {
            return [
                'authorized' => false,
                'is_admin' => false,
                'is_kepsek' => false,
                'is_piket' => false,
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => null,
                'guru' => null,
                'reason' => 'user_not_found',
                'message' => 'Sesi pengguna tidak valid.',
            ];
        }

        // 1. Cek Admin. isAdmin() sudah menerapkan aturan yang benar:
        // nama grup adalah penentu, ID grup 1 hanya fallback bila nama
        // kosong. Jangan tambahkan cek role-id 1 terpisah di sini — pada
        // instalasi yang urutan pembuatan grupnya berbeda, guru bisa
        // kebetulan ber-ID 1 dan langsung menjadi "admin".
        if ($this->isAdmin() || $this->inGroup('admin')) {
            return [
                'authorized' => true,
                'is_admin' => true,
                'is_kepsek' => false,
                'is_piket' => true, // Admin punya akses penuh
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => $user,
                'guru' => null,
                'reason' => 'admin',
                'message' => 'Akses sebagai Administrator',
            ];
        }

        // 1b. Cek Kepala Sekolah — group/role kepsek langsung lolos
        $roleNameRaw = $this->authUserModel()?->role_name;
        $roleName = strtolower(trim((string) ($roleNameRaw ?? '')));
        if ($this->inGroup('kepsek') || in_array($roleName, ['kepsek', 'kepala sekolah', 'kepala_sekolah'], true)) {
            return [
                'authorized' => true,
                'is_admin' => false,
                'is_kepsek' => true,
                'is_piket' => true, // Kepsek punya akses penuh seperti admin
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => $user,
                'guru' => null,
                'reason' => 'kepsek',
                'message' => 'Akses sebagai Kepala Sekolah',
            ];
        }

        // 1c. Cek guru yang menjabat Kepala Sekolah (tugas tambahan / jabatan / data setting sekolah)
        if ($this->isKepalaSekolah(static::intVal($user->id))) {
            return [
                'authorized' => true,
                'is_admin' => false,
                'is_kepsek' => true,
                'is_piket' => true, // Kepsek punya akses penuh seperti admin
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => $user,
                'guru' => null,
                'reason' => 'kepsek',
                'message' => 'Akses sebagai Kepala Sekolah',
            ];
        }

        // 2. Cek Guru Piket
        $db = DB::connection();
        $guru = null;
        try {
            $guru = $db->table('master_guru')
                ->where('id_user', $user->id)
                ->first();
        } catch (\Throwable $e) {
        }

        if (! $guru) {
            return [
                'authorized' => false,
                'is_admin' => false,
                'is_kepsek' => false,
                'is_piket' => false,
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => $user,
                'guru' => null,
                'reason' => 'not_guru',
                'message' => 'Akses ditolak: Menu ini hanya dapat diakses oleh Admin, Kepala Sekolah, Guru Piket, atau Wali Kelas.',
            ];
        }

        $idGuru = static::intVal($guru->id_guru);
        $hariIni = self::getHariIndo(date('l'));
        try {
            $tp = DB::table('master_tp')->where('active', 1)->first();
            $smt = DB::table('master_smt')->where('active', 1)->first();
        } catch (\Throwable $e) {
            $tp = null;
            $smt = null;
        }

        $isPiket = false;

        // a. Cek jadwal piket hari ini di piket_jadwal
        if (Schema::hasTable('piket_jadwal')) {
            $builder = $db->table('piket_jadwal')
                ->where('id_guru', $idGuru)
                ->where('hari', $hariIni);
            if ($tp && $smt) {
                $builder->where(function ($q) use ($tp, $smt) {
                    $q->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt)->orWhere('id_tp', 0);
                });
            }
            if ($builder->count() > 0) {
                $isPiket = true;
            }
        }

        // b. Cek apakah ada tugas tambahan piket di master_guru
        if (! $isPiket && ! empty($guru->tgs_tambahan) && stripos($guru->tgs_tambahan, 'piket') !== false) {
            $isPiket = true;
        }

        // c. Cek group / role piket
        $roleNameRaw = $this->authUserModel()?->role_name;
        if (! $isPiket && ($this->inGroup('piket') || (string) ($roleNameRaw ?? '') === 'piket')) {
            $isPiket = true;
        }

        // d. Cek jika guru terdaftar di piket_jadwal secara umum (jika jadwal hari ini belum diset sama sekali)
        if (! $isPiket && Schema::hasTable('piket_jadwal')) {
            $totalPiketHariIni = $db->table('piket_jadwal')->where('hari', $hariIni)->count();
            if ($totalPiketHariIni === 0) {
                $isPiketTim = $db->table('piket_jadwal')->where('id_guru', $idGuru)->count() > 0;
                if ($isPiketTim) {
                    $isPiket = true;
                }
            }
        }

        if ($isPiket) {
            return [
                'authorized' => true,
                'is_admin' => false,
                'is_kepsek' => false,
                'is_piket' => true,
                'is_wali' => false,
                'wali_kelas' => [],
                'user' => $user,
                'guru' => $guru,
                'reason' => 'guru_piket',
                'message' => 'Akses sebagai Guru Piket',
            ];
        }

        // 3. Cek Wali Kelas — akses terbatas hanya pada kelas perwaliannya
        $waliKelas = $this->getWaliKelasIds($idGuru, static::intVal($user->id));
        if (! empty($waliKelas)) {
            return [
                'authorized' => true,
                'is_admin' => false,
                'is_kepsek' => false,
                'is_piket' => false,
                'is_wali' => true,
                'wali_kelas' => $waliKelas,
                'user' => $user,
                'guru' => $guru,
                'reason' => 'wali_kelas',
                'message' => 'Akses sebagai Wali Kelas',
            ];
        }

        return [
            'authorized' => false,
            'is_admin' => false,
            'is_kepsek' => false,
            'is_piket' => false,
            'is_wali' => false,
            'wali_kelas' => [],
            'user' => $user,
            'guru' => $guru,
            'reason' => 'not_piket_today',
            'message' => 'Hanya dapat diakses oleh Guru Piket yang bertugas hari ini ('.$hariIni.'), Wali Kelas, Kepala Sekolah, atau Admin.',
        ];
    }

    /**
     * Ambil daftar id_kelas perwalian seorang guru pada TP/SMT aktif.
     * Sumber utama: jabatan_guru id_jabatan = 4 (Wali Kelas).
     * Fallback: master_kelas.guru_id (kolom wali di master kelas).
     *
     * @return int[] daftar id_kelas unik
     */
    private function getWaliKelasIds(int $idGuru, int $userId = 0): array
    {
        $ids = [];
        if ($idGuru <= 0) {
            return $ids;
        }

        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            return $ids;
        }

        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        // 1. jabatan_guru id_jabatan = 4 (Wali Kelas)
        try {
            if (Schema::hasTable('jabatan_guru')) {
                $builder = $db->table('jabatan_guru')->select('id_kelas')->where('id_guru', $idGuru)->where('id_jabatan', 4);
                if ($tp && Schema::hasColumn('jabatan_guru', 'id_tp')) {
                    $builder->where('id_tp', $tp->id_tp);
                }
                if ($smt && Schema::hasColumn('jabatan_guru', 'id_smt')) {
                    $builder->where('id_smt', $smt->id_smt);
                }
                foreach ($builder->get() as $r) {
                    if (static::intVal($r->id_kelas ?? 0) > 0) {
                        $ids[] = static::intVal($r->id_kelas);
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        // 2. Fallback: master_kelas.guru_id
        try {
            if (Schema::hasTable('master_kelas') && Schema::hasColumn('master_kelas', 'guru_id')) {
                $builder = $db->table('master_kelas')->select('id_kelas')->where('guru_id', $idGuru);
                if ($tp && Schema::hasColumn('master_kelas', 'id_tp')) {
                    $builder->where('id_tp', $tp->id_tp);
                }
                if ($smt && Schema::hasColumn('master_kelas', 'id_smt')) {
                    $builder->where('id_smt', $smt->id_smt);
                }
                foreach ($builder->get() as $r) {
                    if (static::intVal($r->id_kelas ?? 0) > 0) {
                        $ids[] = static::intVal($r->id_kelas);
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Deteksi apakah user adalah Kepala Sekolah.
     * Mencakup: tugas tambahan di users / master_guru (kolom tugas_tambahan
     * maupun tgs_tambahan), jabatan level, dan kecocokan nama/NIP dengan
     * data setting sekolah.
     */
    private function isKepalaSekolah(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        try {
            $db = DB::connection();
        } catch (\Throwable $e) {
            return false;
        }

        $containsKepsek = static function (?string $v): bool {
            $v = strtolower(trim(static::strVal($v)));

            return $v !== '' && (str_contains($v, 'kepala sekolah') || str_contains($v, 'kepsek'));
        };

        // 1. users.tugas_tambahan
        try {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'tugas_tambahan')) {
                $row = $db->table('users')->select('tugas_tambahan')->where('id', $userId)->first();
                if ($row && $containsKepsek($row->tugas_tambahan ?? null)) {
                    return true;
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
                $guruRow = $db->table('master_guru')->select($cols)->where('id_user', $userId)->first();
                if ($guruRow) {
                    if ($containsKepsek($guruRow->tugas_tambahan ?? null) || $containsKepsek($guruRow->tgs_tambahan ?? null)) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        // 3. Jabatan struktural (id_jabatan = 1 atau level mengandung kepsek)
        try {
            if (Schema::hasTable('jabatan_guru') && $guruRow && ! empty($guruRow->id_guru)) {
                $jg = $db->table('jabatan_guru')->select('id_jabatan')->where('id_guru', static::intVal($guruRow->id_guru))->get();
                foreach ($jg as $r) {
                    if (static::intVal($r->id_jabatan ?? 0) === 1) {
                        return true;
                    }
                }
            }
            if (Schema::hasTable('master_guru') && Schema::hasTable('jabatan_guru') && Schema::hasTable('level_guru')) {
                $row = $db->table('master_guru as a')
                    ->select('lg.level as jabatan')
                    ->leftJoin('jabatan_guru as jg', 'jg.id_guru', '=', 'a.id_guru')
                    ->leftJoin('level_guru as lg', 'lg.id_level', '=', 'jg.id_jabatan')
                    ->where('a.id_user', $userId)
                    ->first();
                if ($row && $containsKepsek($row->jabatan ?? null)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        // 4. Kecocokan nama / NIP dengan setting profil sekolah
        try {
            $setting = $this->getSettingRow();
            $kepsekNama = strtolower(trim(static::strVal($setting->kepsek ?? '')));
            $kepsekNip = trim(static::strVal($setting->nip ?? ''));
            if ($guruRow) {
                $namaGuru = strtolower(trim(static::strVal($guruRow->nama_guru ?? '')));
                // Persis sama saja (samakan dengan KepsekService): nama yang
                // saling mengandung bukan bukti jabatan kepala sekolah.
                if ($kepsekNama !== '' && $namaGuru !== '' && $namaGuru === $kepsekNama) {
                    return true;
                }
                $guruNip = trim(static::strVal($guruRow->nip ?? ''));
                if ($kepsekNip !== '' && $guruNip !== '' && $guruNip === $kepsekNip) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HALAMAN UTAMA (KHUSUS ADMIN, KEPALA SEKOLAH, GURU PIKET & WALI KELAS DENGAN URL HASH)
    // Wali kelas dikunci hanya pada kelas perwaliannya.
    // ─────────────────────────────────────────────────────────────────────────

}
