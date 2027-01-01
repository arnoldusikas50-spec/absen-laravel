<?php

namespace App\Http\Controllers\Concerns;

use App\Services\AttendancePolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Helper presensi siswa untuk PresensiSiswaController (PresensiSiswaValidasiHelpers).
 */
trait PresensiSiswaValidasiHelpers
{
    // ─────────────────────────────────────────────────────────────────────────
    // Helper validasi & konteks
    // ─────────────────────────────────────────────────────────────────────────

    private function validTgl(?string $tgl): bool
    {
        if (! is_string($tgl) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $tgl));

        return checkdate($m, $d, $y);
    }

    private function validJam(?string $jam): bool
    {
        return is_string($jam) && (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim(static::strVal($jam)));
    }

    private function normJam(string $jam): string
    {
        $jam = trim(static::strVal($jam));

        return strlen(static::strVal($jam)) === 5 ? $jam.':00' : $jam;
    }

    /** Normalisasi "HH:MM:SS"/"HH:MM" → "HH:MM", fallback bila kosong/tak valid. */
    private static function jamPendek(mixed $jam, string $fallback): string
    {
        $s = substr(trim(static::strVal($jam ?? '')), 0, 5);

        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) ? $s : $fallback;
    }

    /** ID guru pencatat dari sesi (anti-spoofing: abaikan id_guru dari POST). */
    private function resolveGuruId(): ?int
    {
        try {
            $uid = $this->getUserId();
            if (! $uid) {
                return null;
            }
            $row = DB::connection()->table('master_guru')
                ->select('id_guru')->where('id_user', $uid)->first();

            return $row ? static::intVal($row->id_guru) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Pastikan siswa anggota kelas pada TP/SMT aktif (cegah tulis silang). */
    private function isSiswaKelas(int $idSiswa, int $idKelas): bool
    {
        try {
            $db = DB::connection();
            $tp = DB::table('master_tp')->where('active', 1)->first();
            $smt = DB::table('master_smt')->where('active', 1)->first();
            $b = $db->table('kelas_siswa')
                ->where('id_siswa', $idSiswa)->where('id_kelas', $idKelas);
            if ($tp) {
                $b->where('id_tp', $tp->id_tp);
            }
            if ($smt) {
                $b->where('id_smt', $smt->id_smt);
            }
            if ($b->count() === 0) {
                return false;
            }

            // Hanya siswa AKTIF (buku_induk.status = '1') boleh diabsen.
            // LULUS (2) / PINDAH (3) / KELUAR (4) ditolak di semua jalur tulis.
            return static::isSiswaAktif($idSiswa);
        } catch (\Throwable $e) {
            // Fail-closed: saat ragu, tolak tulis daripada bocor ke kelas lain
            return false;
        }
    }

    /**
     * Status AKTIF? (buku_induk.status = '1').
     * Tanpa baris buku_induk (data lama) dianggap AKTIF.
     */
    public static function isSiswaAktif(int $idSiswa): bool
    {
        if ($idSiswa <= 0) {
            return false;
        }
        try {
            $db = DB::connection();
            if (! Schema::hasTable('buku_induk')) {
                return true;
            }
            $row = $db->table('buku_induk')->select('status')
                ->where('id_siswa', $idSiswa)->first();
            if (! $row) {
                return true;
            }

            return static::strVal($row->status ?? '1') === '1';
        } catch (\Throwable $e) {
            return true;
        }
    }

    private function canManageSiswa(): bool
    {
        return $this->isAdmin() || $this->isGuru();
    }

    /**
     * Kelas yang boleh dikelola pengguna ini; null = semua.
     * - Admin: semua kelas.
     * - Guru piket hari ini: semua kelas (butuh lintas kelas).
     * - Guru lain yang punya data penugasan TP/SMT aktif: hanya kelas
     *   perwalian (jabatan 4 / master_kelas.guru_id) + kelas yang diampu.
     * - Guru TANPA data penugasan sama sekali: TIDAK ADA kelas (fail-closed).
     *   Dulu fallback-nya "semua kelas", yang berarti guru biasa praktis
     *   bisa mengelola presensi kelas lain cukup dengan menebak id_kelas
     *   selama data admin belum lengkap. Admin wajib melengkapi jabatan;
     *   kepala sekolah dan piket hari ini tetap bebas lintas kelas.
     *
     * @return list<int>|null
     */
    private function allowedKelasIds(): ?array
    {
        if ($this->isAdmin() || $this->isKepsek()) {
            return null;
        }
        $guruId = $this->resolveGuruId();
        if (! $guruId) {
            return [];
        }
        try {
            $db = DB::connection();
            $tp = DB::table('master_tp')->where('active', 1)->first();
            $smt = DB::table('master_smt')->where('active', 1)->first();

            // Piket hari ini bebas lintas kelas
            if ($tp && $smt && Schema::hasTable('piket_jadwal')) {
                $onDuty = $db->table('piket_jadwal')
                    ->where('hari', $this->hariIndo(date('l')))
                    ->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt)
                    ->where('id_guru', $guruId)->count() > 0;
                if ($onDuty) {
                    return null;
                }
            }

            $ids = [];
            $adaPenugasan = false;
            if (Schema::hasTable('jabatan_guru')) {
                $jb = $db->table('jabatan_guru')->select('id_kelas', 'mapel_kelas')->where('id_guru', $guruId);
                if ($tp && Schema::hasColumn('jabatan_guru', 'id_tp')) {
                    $jb->where('id_tp', $tp->id_tp);
                }
                if ($smt && Schema::hasColumn('jabatan_guru', 'id_smt')) {
                    $jb->where('id_smt', $smt->id_smt);
                }
                $rows = $jb->get();
                if ($rows->isNotEmpty()) {
                    $adaPenugasan = true;
                }
                foreach ($rows as $r) {
                    if (static::intVal($r->id_kelas ?? 0) > 0) {
                        $ids[] = static::intVal($r->id_kelas);
                    }
                    foreach (static::parseKelasMapel($r->mapel_kelas ?? null) as $kid) {
                        $ids[] = $kid;
                    }
                }
            }
            // Fallback wali: master_kelas.guru_id
            try {
                if (Schema::hasTable('master_kelas') && Schema::hasColumn('master_kelas', 'guru_id')) {
                    $mk = $db->table('master_kelas')->select('id_kelas')->where('guru_id', $guruId);
                    if ($tp && Schema::hasColumn('master_kelas', 'id_tp')) {
                        $mk->where('id_tp', $tp->id_tp);
                    }
                    if ($smt && Schema::hasColumn('master_kelas', 'id_smt')) {
                        $mk->where('id_smt', $smt->id_smt);
                    }
                    $walis = $mk->get();
                    if ($walis->isNotEmpty()) {
                        $adaPenugasan = true;
                    }
                    foreach ($walis as $r) {
                        $ids[] = static::intVal($r->id_kelas);
                    }
                }
            } catch (\Throwable $e) {
            }
            if (! $adaPenugasan) {
                return [];
            } // fail-closed: tanpa penugasan tidak ada kelas yang boleh dikelola
            $ids = array_values(array_unique(array_filter($ids)));

            return $ids;
        } catch (\Throwable $e) {
            return []; // fail-closed
        }
    }

    private function kelasAllowed(int $idKelas): bool
    {
        $allowed = $this->allowedKelasIds();

        return $allowed === null || in_array($idKelas, $allowed, true);
    }

    private function hariIndo(string $day): string
    {
        return [
            'Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ][$day] ?? $day;
    }

    /** Ambil id_kelas numerik dari kolom mapel_kelas (JSON baru / serialize lama). */
    /** @return list<int> */
    private static function parseKelasMapel(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === 'b:0;') {
            return [];
        }
        $decoded = null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                try {
                    $tmp = unserialize($raw, ['allowed_classes' => false]);
                    if (is_array($tmp)) {
                        $decoded = $tmp;
                    }
                } catch (\Throwable $e) {
                    return [];
                }
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }
        if (! is_array($decoded)) {
            return [];
        }
        $ids = [];
        foreach ($decoded as $m) {
            if (! is_array($m) || empty($m['kelas_mapel']) || ! is_array($m['kelas_mapel'])) {
                continue;
            }
            foreach ($m['kelas_mapel'] as $km) {
                if (! is_array($km)) {
                    continue;
                }
                $kid = static::intVal($km['kelas'] ?? 0);
                if ($kid > 0) {
                    $ids[] = $kid;
                }
            }
        }

        return $ids;
    }

    /** Deteksi error unique-key (untuk retry upsert anti-balapan). */
    private static function isDuplicateKey(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage().' '.$e->getCode());

        return str_contains($m, 'duplicate') || str_contains($m, '1062')
            || str_contains($m, 'uq_ps') || str_contains($m, 'unique constraint');
    }

    /**
     * Hitung ringkasan harian dari daftar monitoring + agregat model.
     * "Belum" = seluruh siswa tanpa status HADIR/SAKIT/IZIN/ALPA/BDR
     * (mencakup baris TANPA_KETERANGAN maupun yang belum ada barisnya).
     * Kunci 'tanpa' (JSON) dan 'belum' (PDF) sengaja dua-duanya diisi.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, int>
     */
    private static function hitungStatHarian(array $data, ?object $stat): array
    {
        $totalSiswa = count($data);
        $hadir = static::intVal($stat->hadir ?? 0);
        $sakit = static::intVal($stat->sakit ?? 0);
        $izin = static::intVal($stat->izin ?? 0);
        $alpa = static::intVal($stat->alpa ?? 0);
        $bdr = static::intVal($stat->bdr ?? 0);
        $belum = max(0, $totalSiswa - $hadir - $sakit - $izin - $alpa - $bdr);

        return [
            'hadir' => $hadir, 'sakit' => $sakit, 'izin' => $izin,
            'alpa' => $alpa, 'bdr' => $bdr, 'tanpa' => $belum, 'belum' => $belum, 'total' => $totalSiswa,
        ];
    }

    /**
     * Cek apakah tanggal tersebut adalah hari libur (mingguan atau nasional).
     * Mengembalikan string keterangan libur, atau null jika hari kerja.
     * Sumber tunggal: App\Services\AttendancePolicy.
     */
    private function isHariLibur(string $tgl): ?string
    {
        try {
            return AttendancePolicy::alasanLibur($tgl);
        } catch (\Throwable $e) {
            // Biarkan null (tidak memblok)
        }

        return null;
    }
}
