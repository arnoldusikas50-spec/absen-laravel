<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\PiketModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Models\User;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\AttendanceRecorder;
use App\Services\AvatarService;
use App\Services\GuruTerawalService;
use App\Services\PresensiSiswaSyncService;
use App\Services\WajibJurnalPulangService;
use App\Services\WajibPiketPulangService;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pencarian siswa/guru dan pemrosesan scan presensi (QR, RFID, sidik jari).
 */
trait ProcessesAttendanceScan
{
    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE HELPERS
    // ─────────────────────────────────────────────────────────────────────────

    /** Cari siswa berdasarkan NIS, NISN, atau id_siswa yang di-encode di QR */
    private function findSiswaByQr(string $qrValue): ?\stdClass
    {
        try {
            $db = DB::connection();

            // Satu resolusi untuk semua jalur (QR kamera, USB scanner, RFID):
            // NIS → NISN → nomor_rfid → id_siswa. nomor_rfid ikut dibaca agar
            // pemanggil bisa menyimpulkan metode scan dari nomor yang cocok,
            // dan tidak dimasukkan bila migrasi RFID belum dijalankan.
            $cols = ['id_siswa', 'nama', 'nis', 'nisn', 'foto', 'jenis_kelamin'];
            if (Schema::hasColumn('master_siswa', 'nomor_rfid')) {
                $cols[] = 'nomor_rfid';
            }

            $row = $db->table('master_siswa')
                ->select($cols)
                ->where('nis', $qrValue)
                ->first();

            if (! $row && ! empty($qrValue)) {
                $row = $db->table('master_siswa')
                    ->select($cols)
                    ->where('nisn', $qrValue)
                    ->first();
            }

            // Nomor kartu RFID diperiksa lebih dulu: nomor inilah yang dicetak
            // sebagai QR/barcode, dan UID numerik tidak boleh tertukar dengan
            // id_siswa yang kebetulan angkanya sama.
            if (! $row && Schema::hasColumn('master_siswa', 'nomor_rfid') && ! empty($qrValue)) {
                $cleanQr = strtolower(str_replace([':', ' ', '-'], '', trim(static::strVal($qrValue))));
                $row = $db->table('master_siswa')
                    ->select($cols)
                    ->where('nomor_rfid', $qrValue)
                    ->orWhere(function ($q) use ($cleanQr) {
                        if ($cleanQr !== '') {
                            $q->whereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [$cleanQr]);
                        }
                    })
                    ->first();
            }

            if (! $row && is_numeric($qrValue) && static::intVal($qrValue) > 0) {
                $row = $db->table('master_siswa')
                    ->select($cols)
                    ->where('id_siswa', static::intVal($qrValue))
                    ->first();
            }

            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cari siswa berdasarkan nomor_rfid (UID kartu RFID).
     */
    private function findSiswaByRfid(string $rfidValue): ?\stdClass
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_siswa') || ! Schema::hasColumn('master_siswa', 'nomor_rfid')) {
                return null;
            }
            $cleanVal = strtolower(str_replace([':', ' ', '-'], '', trim(static::strVal($rfidValue))));
            $query = $db->table('master_siswa')
                ->select('id_siswa', 'nama', 'nis', 'nisn', 'foto', 'jenis_kelamin', 'nomor_rfid')
                ->where('nomor_rfid', $rfidValue);

            if ($cleanVal !== '') {
                $query->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [$cleanVal]);
            }

            $row = $query->first();

            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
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

    /** Ambil id_kelas aktif milik siswa pada TP/SMT aktif */
    private function getKelasAktifSiswa(int $idSiswa): int
    {
        try {
            $tp = DB::table('master_tp')->where('active', 1)->first();
            $smt = DB::table('master_smt')->where('active', 1)->first();
            if (! $tp || ! $smt) {
                return 0;
            }

            $db = DB::connection();
            $row = $db->table('kelas_siswa')
                ->select('id_kelas')
                ->where('id_siswa', $idSiswa)
                ->where('id_tp', $tp->id_tp)
                ->where('id_smt', $smt->id_smt)
                ->first();

            return $row ? static::intVal($row->id_kelas) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Ambil nama kelas berdasarkan id_kelas */
    private function getKelasName(int $idKelas): string
    {
        if ($idKelas <= 0) {
            return '';
        }
        try {
            $row = DB::connection()->table('master_kelas')
                ->select('nama_kelas')
                ->where('id_kelas', $idKelas)
                ->first();

            return $row === null ? '' : static::strVal($row->nama_kelas ?? null);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Resolve id_guru dari user yang sedang login */
    private function resolveGuruId(): ?int
    {
        try {
            $uid = $this->getUserId();
            if (! $uid) {
                return null;
            }
            $row = DB::connection()->table('master_guru')
                ->select('id_guru')
                ->where('id_user', $uid)
                ->first();

            return $row ? static::intVal($row->id_guru) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Proses check-in */
    /** @param array{lat?: float|int|null, lng?: float|int|null, akurasi?: int|float|null, lokasi_id?: int|null} $scanLoc */
    private function processCheckIn(
        Connection $db, \stdClass $siswa, ?\stdClass $existing,
        int $idKelas, ?int $idGuru, string $tanggal, string $jam, array $scanLoc = [], string $source = 'qr'
    ): JsonResponse {
        $hasJamCol = Schema::hasColumn('presensi_siswa', 'jam');
        $locCols = [];
        foreach (['lat_masuk' => $scanLoc['lat'] ?? null, 'lng_masuk' => $scanLoc['lng'] ?? null,
            'akurasi_masuk' => $scanLoc['akurasi'] ?? null, 'lokasi_id' => $scanLoc['lokasi_id'] ?? null] as $col => $val) {
            if ($val !== null && Schema::hasColumn('presensi_siswa', $col)) {
                $locCols[$col] = $val;
            }
        }
        // Audit sumber (best-effort, kolom baru dari migrasi 20261006).
        try {
            $ip = (string) $this->request->ip();
            if (Schema::hasColumn('presensi_siswa', 'sumber_masuk')) {
                $locCols['sumber_masuk'] = $source;
            }
            if ($ip !== '' && Schema::hasColumn('presensi_siswa', 'ip_masuk')) {
                $locCols['ip_masuk'] = substr(static::strVal($ip), 0, 45);
            }
        } catch (\Throwable $e) {
        }

        if ($existing) {
            if (! empty($existing->jam_masuk)) {
                return $this->response->json([
                    'status' => false,
                    'type' => 'already_in',
                    'message' => "{$siswa->nama} sudah absen masuk pukul ".substr(static::strVal($existing->jam_masuk), 0, 5).'.',
                    'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
                ]);
            }
            if (in_array($existing->status, ['SAKIT', 'IZIN'], true)) {
                return $this->response->json([
                    'status' => false,
                    'type' => 'izin',
                    'message' => "{$siswa->nama} berstatus {$existing->status}.",
                    'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
                ]);
            }

            $updateData = [
                'jam_masuk' => $jam,
                'status' => 'HADIR',
                'id_guru' => $idGuru ?? $existing->id_guru,
                'updated_at' => date('Y-m-d H:i:s'),
            ] + $locCols;
            if ($hasJamCol && empty($existing->jam)) {
                $updateData['jam'] = $jam;
            }
            // Guard idempoten: dua scan masuk paralel atas baris yang sama
            // tidak boleh sama-sama menulis jam_masuk lalu menjalankan sinkron
            // poin/sync telat ganda. Update hanya bila jam_masuk masih kosong.
            $terupdate = $db->table('presensi_siswa')
                ->where('id', $existing->id)
                ->whereNull('jam_masuk')
                ->update($updateData);
            if ($terupdate === 0) {
                $finalIn = $db->table('presensi_siswa')->select('jam_masuk')->where('id', $existing->id)->first();

                return $this->response->json([
                    'status' => false,
                    'type' => 'already_in',
                    'message' => "{$siswa->nama} sudah absen masuk pukul ".substr((string) ($finalIn->jam_masuk ?? $jam), 0, 5).'.',
                    'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
                ]);
            }
            PresensiSiswaSyncService::sinkron(static::intVal($existing->id));
            // Sinkron otomatis status TELAT ke arsip piket (best-effort):
            // hanya mengisi bila piket belum mencatat siswa ini.
            try {
                (new PiketModel)->syncTelatOtomatis($tanggal, $idKelas, [static::intVal($siswa->id_siswa)]);
            } catch (\Throwable $e) {
                Log::error('[PresensiSiswaQr::processCheckIn] sync telat: '.$e->getMessage());
            }
        } else {
            $insertData = [
                'id_kelas' => $idKelas,
                'id_siswa' => $siswa->id_siswa,
                'id_mapel' => null,
                'id_guru' => $idGuru,
                'tgl' => $tanggal,
                'jam_masuk' => $jam,
                'status' => 'HADIR',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ] + $locCols;
            if ($hasJamCol) {
                $insertData['jam'] = $jam;
            }
            try {
                $db->table('presensi_siswa')->insert($insertData);
            } catch (\Throwable $e) {
                // Balapan scan ganda (unique key) → anggap sudah absen
                if (self::isDuplicateKeyError($e)) {
                    $existing = $db->table('presensi_siswa')
                        ->where('id_siswa', $siswa->id_siswa)
                        ->where('tgl', $tanggal)
                        ->first();

                    return $this->response->json([
                        'status' => false,
                        'type' => 'already_in',
                        'message' => "{$siswa->nama} sudah absen masuk pukul ".substr((string) ($existing->jam_masuk ?? $jam), 0, 5).'.',
                        'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
                    ]);
                }
                throw $e;
            }
            PresensiSiswaSyncService::sinkron((int) DB::getPdo()->lastInsertId());
            // Sinkron otomatis status TELAT ke arsip piket (best-effort):
            // hanya mengisi bila piket belum mencatat siswa ini.
            try {
                (new PiketModel)->syncTelatOtomatis($tanggal, $idKelas, [static::intVal($siswa->id_siswa)]);
            } catch (\Throwable $e2) {
                Log::error('[PresensiSiswaQr::processCheckIn] sync telat: '.$e2->getMessage());
            }
        }

        $existing = (object) array_merge((array) ($existing ?? []), ['jam_masuk' => $jam, 'status' => 'HADIR', 'id_kelas' => $idKelas]);

        // Flag telat untuk umpan balik kiosk/mobile — tanpa ini UI selalu
        // menampilkan "Hadir Tepat Waktu" meski siswa scan setelah batas masuk.
        $telatMenit = 0;
        $batasMasukLabel = '';
        try {
            $hit = AttendancePolicy::telat(
                $tanggal,
                $jam,
                $this->getJadwalEfektifSiswa($tanggal)
            );
            $telatMenit = $hit['telat_menit'];
            $batasMasukLabel = $hit['batas'];
        } catch (\Throwable $e) {
        }

        return $this->response->json([
            'status' => true,
            'type' => 'check_in',
            'metode' => $source,
            'message' => "{$siswa->nama} berhasil absen masuk pukul ".substr(static::strVal($jam), 0, 5).'.'
                .($telatMenit > 0 ? ' Terlambat '.$telatMenit.' menit (batas '.$batasMasukLabel.').' : ''),
            'jam_masuk' => substr(static::strVal($jam), 0, 5),
            'telat' => $telatMenit > 0,
            'telat_menit' => $telatMenit,
            'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
        ]);
    }

    /** Proses check-out */
    /** @param array{lat?: float|int|null, lng?: float|int|null, akurasi?: int|float|null, lokasi_id?: int|null} $scanLoc */
    private function processCheckOut(
        Connection $db, \stdClass $siswa, ?\stdClass $existing,
        int $idKelas, ?int $idGuru, string $tanggal, string $jam, array $scanLoc = [], string $source = 'qr'
    ): JsonResponse {
        if (! $existing || empty($existing->jam_masuk)) {
            return $this->response->json([
                'status' => false,
                'type' => 'not_in',
                'message' => "{$siswa->nama} belum absen masuk hari ini.",
                'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
            ]);
        }
        if (! empty($existing->jam_keluar)) {
            return $this->response->json([
                'status' => false,
                'type' => 'already_out',
                'message' => "{$siswa->nama} sudah absen keluar pukul ".substr(static::strVal($existing->jam_keluar), 0, 5).'.',
                'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
            ]);
        }
        if ($jam < $existing->jam_masuk) {
            $jam = $existing->jam_masuk;
        }

        $locOut = [];
        foreach (['lat_keluar' => $scanLoc['lat'] ?? null, 'lng_keluar' => $scanLoc['lng'] ?? null] as $col => $val) {
            if ($val !== null && Schema::hasColumn('presensi_siswa', $col)) {
                $locOut[$col] = $val;
            }
        }
        try {
            $ipOut = (string) $this->request->ip();
            if (Schema::hasColumn('presensi_siswa', 'sumber_keluar')) {
                $locOut['sumber_keluar'] = $source;
            }
            if ($ipOut !== '' && Schema::hasColumn('presensi_siswa', 'ip_keluar')) {
                $locOut['ip_keluar'] = substr(static::strVal($ipOut), 0, 45);
            }
            // Jam keluar akhirnya tercatat → penanda cron tidak berlaku lagi.
            if (Schema::hasColumn('presensi_siswa', 'pulang_tidak_tercatat')) {
                $locOut['pulang_tidak_tercatat'] = 0;
            }
        } catch (\Throwable $e) {
        }
        // Guard idempoten: update hanya bila jam_keluar masih kosong sehingga
        // dua scan keluar paralel tidak saling menimpa (last-write-wins).
        $terupdate = $db->table('presensi_siswa')
            ->where('id', $existing->id)
            ->whereNull('jam_keluar')
            ->update([
                'jam_keluar' => $jam,
                // Pertahankan pencatat masuk; jangan timpa dengan pemindai keluar.
                'id_guru' => ! empty($existing->id_guru) ? $existing->id_guru : $idGuru,
                'updated_at' => date('Y-m-d H:i:s'),
            ] + $locOut);
        if ($terupdate === 0) {
            $finalOut = $db->table('presensi_siswa')->select('jam_keluar')->where('id', $existing->id)->first();
            $shown = ! empty($finalOut->jam_keluar) ? substr(static::strVal($finalOut->jam_keluar), 0, 5) : substr(static::strVal($jam), 0, 5);

            return $this->response->json([
                'status' => false,
                'type' => 'already_out',
                'message' => "{$siswa->nama} sudah absen keluar pukul ".$shown.'.',
                'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
            ]);
        }
        try {
            PresensiSiswaSyncService::sinkron(static::intVal($existing->id));
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::processCheckOut] sinkron poin: '.$e->getMessage());
        }

        $existing = (object) array_merge((array) $existing, ['jam_keluar' => $jam, 'id_kelas' => $idKelas]);

        return $this->response->json([
            'status' => true,
            'type' => 'check_out',
            'metode' => $source,
            'message' => "{$siswa->nama} berhasil absen keluar pukul ".substr(static::strVal($jam), 0, 5).'.',
            'jam_keluar' => substr(static::strVal($jam), 0, 5),
            'siswa' => $this->formatSiswaInfo($siswa, $existing, $idKelas),
        ]);
    }

    /**
     * Format info ringkas siswa untuk response JSON
     *
     * @return array<string, mixed>
     */
    private function formatSiswaInfo(\stdClass $siswa, ?\stdClass $presensi = null, int $idKelas = 0): array
    {
        $resolvedKelasId = $idKelas > 0 ? $idKelas : static::intVal($presensi->id_kelas ?? 0);
        $namaKelas = $resolvedKelasId > 0 ? $this->getKelasName($resolvedKelasId) : '';
        if ($namaKelas === '') {
            $kId = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
            if ($kId > 0) {
                $namaKelas = $this->getKelasName($kId);
            }
        }

        return [
            'id_siswa' => static::intVal($siswa->id_siswa),
            'nama' => static::strVal($siswa->nama),
            'nis' => static::strVal($siswa->nis ?? ''),
            'nisn' => static::strVal($siswa->nisn ?? ''),
            'nama_kelas' => $namaKelas,
            'foto' => $this->resolveAvatar($siswa),
            'jam_masuk' => $presensi ? substr(static::strVal($presensi->jam_masuk ?? ''), 0, 5) : null,
            'jam_keluar' => $presensi ? substr(static::strVal($presensi->jam_keluar ?? ''), 0, 5) : null,
            'status' => $presensi ? ($presensi->status ?? null) : null,
        ];
    }

    /** Resolusi URL foto siswa */
    private function resolveAvatar(\stdClass $siswa): string
    {
        return AvatarService::untukSiswa($siswa, '#e11d48');
    }

    /**
     * Stats ringkas scan hari ini
     *
     * @return array<string, mixed>
     */
    private function getStatsHariIni(string $tanggal, ?int $idKelas = null): array
    {
        try {
            $db = DB::connection();

            $builder = $db->table('presensi_siswa as ps')
                ->selectRaw("COUNT(ps.id) as total,
                          SUM(CASE WHEN ps.status = 'HADIR' OR ps.status = 'LATE' THEN 1 ELSE 0 END) as hadir,
                          SUM(CASE WHEN ps.jam_masuk IS NOT NULL AND ps.jam_masuk != '' THEN 1 ELSE 0 END) as masuk,
                          SUM(CASE WHEN ps.jam_keluar IS NOT NULL AND ps.jam_keluar != '' THEN 1 ELSE 0 END) as keluar,
                          SUM(CASE WHEN ps.status = 'LATE' OR ps.keterangan LIKE '%terlambat%' THEN 1 ELSE 0 END) as terlambat")
                ->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ps.id_siswa')
                ->where(function ($q) {
                    $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                })
                ->where('ps.tgl', $tanggal);

            if ($idKelas !== null && $idKelas > 0) {
                $builder->where('ps.id_kelas', $idKelas);
            }

            $row = $builder->first();

            $totalSiswa = static::intVal($row->total ?? 0);
            $hadirSiswa = static::intVal($row->hadir ?? 0);
            $masukSiswa = static::intVal($row->masuk ?? 0);
            $keluarSiswa = static::intVal($row->keluar ?? 0);
            $terlambatSiswa = static::intVal($row->terlambat ?? 0);

            $guruHadir = 0;
            $guruMasuk = 0;
            $guruKeluar = 0;
            $guruTerlambat = 0;

            if ($idKelas === null || $idKelas <= 0) {
                if (Schema::hasTable('absensi_harian')) {
                    $gRow = $db->table('absensi_harian')
                        ->selectRaw("COUNT(id) as total,
                                  SUM(CASE WHEN jam_masuk IS NOT NULL AND jam_masuk != '' THEN 1 ELSE 0 END) as masuk,
                                  SUM(CASE WHEN jam_pulang IS NOT NULL AND jam_pulang != '' THEN 1 ELSE 0 END) as keluar,
                                  SUM(CASE WHEN (telat_menit IS NOT NULL AND telat_menit > 0) OR status_masuk = 'LATE' THEN 1 ELSE 0 END) as terlambat")
                        ->where('tgl', $tanggal)
                        ->first();
                    if ($gRow) {
                        // Hadir = sudah jam_masuk (bukan sekadar row ada).
                        $guruMasuk = static::intVal($gRow->masuk ?? 0);
                        $guruHadir = $guruMasuk > 0 ? $guruMasuk : static::intVal($gRow->total ?? 0);
                        $guruKeluar = static::intVal($gRow->keluar ?? 0);
                        $guruTerlambat = static::intVal($gRow->terlambat ?? 0);
                    }
                }
            }

            return [
                'total' => $totalSiswa + $guruHadir,
                'hadir' => $hadirSiswa + $guruHadir,
                'masuk' => $masukSiswa + $guruMasuk,
                'keluar' => $keluarSiswa + $guruKeluar,
                'terlambat' => $terlambatSiswa + $guruTerlambat,
                'siswa_hadir' => $hadirSiswa,
                'guru_hadir' => $guruHadir,
            ];
        } catch (\Throwable $e) {
            return ['total' => 0, 'hadir' => 0, 'masuk' => 0, 'keluar' => 0, 'terlambat' => 0, 'siswa_hadir' => 0, 'guru_hadir' => 0];
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DUKUNGAN PRESENSI GURU / GTK VIA QR SCANNER
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Cari guru berdasarkan NIP, kode_guru, username, nuptk, no_ktp, atau id_guru
     */
    private function findGuruByQr(string $qrValue): ?\stdClass
    {
        $clean = trim(static::strVal($qrValue));
        if (stripos($clean, 'GURU:') === 0 || stripos($clean, 'GTK:') === 0) {
            $clean = trim(substr(static::strVal($clean), strpos($clean, ':') + 1));
        }

        if ($clean === '') {
            return null;
        }

        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_guru')) {
                return null;
            }

            $builder = $db->table('master_guru');

            // 1. NIP
            $row = (clone $builder)->where('nip', $clean)->first();
            if ($row) {
                return $row;
            }

            // 2. Kode Guru (mis. GR001, KEPSEK)
            $row = (clone $builder)->where('kode_guru', $clean)->first();
            if ($row) {
                return $row;
            }

            // 3. Username
            $row = (clone $builder)->where('username', $clean)->first();
            if ($row) {
                return $row;
            }

            // 4. NUPTK
            if (Schema::hasColumn('master_guru', 'nuptk')) {
                $row = (clone $builder)->where('nuptk', $clean)->first();
                if ($row) {
                    return $row;
                }
            }

            // 5. No KTP / NIK
            if (Schema::hasColumn('master_guru', 'no_ktp')) {
                $row = (clone $builder)->where('no_ktp', $clean)->first();
                if ($row) {
                    return $row;
                }
            }

            // 6. Nomor RFID Guru — nomor kartu yang sama dengan QR cetak.
            // Dicek sebelum id agar UID numerik tidak tertukar dengan id_guru.
            if (Schema::hasColumn('master_guru', 'nomor_rfid')) {
                $row = (clone $builder)->where('nomor_rfid', $clean)->first();
                if ($row) {
                    return $row;
                }
            }

            // 7. Angka: id_guru atau id_user
            if (is_numeric($clean) && static::intVal($clean) > 0) {
                $row = (clone $builder)->where('id_guru', static::intVal($clean))->first();
                if ($row) {
                    return $row;
                }
                $row = (clone $builder)->where('id_user', static::intVal($clean))->first();
                if ($row) {
                    return $row;
                }
            }

            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cari guru/GTK berdasarkan nomor_rfid (UID kartu RFID).
     */
    private function findGuruByRfid(string $rfidValue): ?\stdClass
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_guru') || ! Schema::hasColumn('master_guru', 'nomor_rfid')) {
                return null;
            }
            $cleanVal = strtolower(str_replace([':', ' ', '-'], '', trim(static::strVal($rfidValue))));
            $query = $db->table('master_guru')
                ->select('id_guru', 'id_user', 'nama_guru', 'nip', 'kode_guru', 'username', 'foto', 'nomor_rfid')
                ->where('nomor_rfid', $rfidValue);

            if ($cleanVal !== '') {
                $query->orWhereRaw("LOWER(REPLACE(REPLACE(REPLACE(nomor_rfid, ':', ''), ' ', ''), '-', '')) = ?", [$cleanVal]);
            }

            $row = $query->first();

            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cari siswa berdasarkan fingerprint_uid (UserID mesin sidik jari GEISA).
     */
    private function findSiswaByFingerprint(string $fingerprintUid): ?\stdClass
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_siswa') || ! Schema::hasColumn('master_siswa', 'fingerprint_uid')) {
                return null;
            }
            $row = $db->table('master_siswa')
                ->select('id_siswa', 'nama', 'nis', 'nisn', 'foto', 'jenis_kelamin', 'fingerprint_uid')
                ->where('fingerprint_uid', $fingerprintUid)
                ->first();

            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cari guru/GTK berdasarkan fingerprint_uid (UserID mesin sidik jari GEISA).
     */
    private function findGuruByFingerprint(string $fingerprintUid): ?\stdClass
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('master_guru') || ! Schema::hasColumn('master_guru', 'fingerprint_uid')) {
                return null;
            }
            $row = $db->table('master_guru')
                ->select('id_guru', 'id_user', 'nama_guru', 'nip', 'kode_guru', 'username', 'foto', 'fingerprint_uid')
                ->where('fingerprint_uid', $fingerprintUid)
                ->first();

            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Proses absensi harian Guru via QR Scan (Masuk & Keluar)
     */
    /** @param array{lat?: float|int|null, lng?: float|int|null, akurasi?: int|float|null, lokasi_id?: int|null} $scanLoc */
    private function processGuruScan(\stdClass $guru, string $mode, string $tanggal, array $scanLoc = [], string $source = 'qr'): JsonResponse
    {
        $db = DB::connection();
        if (! Schema::hasTable('absensi_harian')) {
            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Tabel absensi guru belum siap di database.',
            ]);
        }

        // Resolve userId
        $userId = static::intVal($guru->id_user ?? 0);
        if ($userId <= 0 && ! empty($guru->username) && Schema::hasTable('users')) {
            $uRow = $db->table('users')->where('username', $guru->username)->first();
            if ($uRow) {
                $userId = static::intVal($uRow->id);
            }
        }
        if ($userId <= 0) {
            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => "Akun login untuk {$guru->nama_guru} belum terhubung ke sistem pengguna.",
                'guru' => $this->formatGuruInfo($guru, null),
            ]);
        }

        $jam = $this->jamScan();
        $recordedTime = $this->recordedTimeScan();

        try {
            $existing = $db->table('absensi_harian')
                ->where('user_id', $userId)
                ->where('tgl', $tanggal)
                ->first();

            if ($mode === 'masuk') {
                return $this->processGuruCheckIn($db, $guru, $existing, $userId, $tanggal, $jam, $recordedTime, $scanLoc, $source);
            } else {
                return $this->processGuruCheckOut($db, $guru, $existing, $userId, $tanggal, $jam, $recordedTime, $scanLoc, $source);
            }
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::processGuruScan] '.$e->getMessage());

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Terjadi kesalahan sistem saat memproses presensi guru — periksa log aplikasi.',
            ]);
        }
    }

    /**
     * Check-in harian guru via QR
     */
    /** @param array{lat?: float|int|null, lng?: float|int|null, akurasi?: int|float|null, lokasi_id?: int|null} $scanLoc */
    private function processGuruCheckIn(
        Connection $db, \stdClass $guru, ?\stdClass $existing, int $userId,
        string $tanggal, string $jam, string $recordedTime, array $scanLoc = [], string $source = 'qr'
    ): JsonResponse {
        if ($existing && ! empty($existing->jam_masuk)) {
            $masukStr = strlen(static::strVal($existing->jam_masuk)) >= 16
                ? substr(static::strVal($existing->jam_masuk), 11, 5)
                : substr(static::strVal($existing->jam_masuk), 0, 5);

            return $this->response->json([
                'status' => false,
                'type' => 'already_in',
                'role' => 'guru',
                'message' => "{$guru->nama_guru} sudah absen masuk pukul {$masukStr}.",
                'jam_masuk' => $masukStr,
                'guru' => $this->formatGuruInfo($guru, $existing),
            ]);
        }

        // Resolusi jadwal kerja & shift
        $dayIso = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwalHarian = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwalHarian = $db->table('absensi_jadwal_kerja')->where('hari', $dayIso)->first();
        }

        $attSetting = null;
        if (Schema::hasTable('absensi_setting')) {
            $attSetting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
        }
        if (! $attSetting) {
            $attSetting = (object) [
                'jam_masuk' => '07:30:00',
                'jam_pulang' => '15:00:00',
                'grace_period' => 15,
                'denda_tier_1' => 100,
                'point_tier_1' => 1,
                'max_denda_bulan' => 0,
            ];
        }

        $shiftModel = new ShiftModel;
        $workSchedule = $shiftModel->getScheduleForUser($userId, $dayIso, $jadwalHarian, $attSetting);
        $jamMasukLimit = $workSchedule['jam_masuk'];
        $graceMins = (int) ($workSchedule['grace_menit'] ?? ($attSetting->grace_period ?? 15));

        // Status masuk & poin/denda lewat AttendanceRecorder — rumus yang
        // sama dengan absen wajah guru, scan NFC, dan rekap.
        $computedIn = (new AttendanceRecorder)->computeCheckin($userId, $tanggal, $recordedTime, $attSetting, [
            'jam_masuk' => $jamMasukLimit,
            'grace_menit' => $graceMins,
        ]);
        $statusMasuk = $computedIn['status_masuk'];
        $telatMenit = $computedIn['telat_menit'];
        $datangAwalMenit = $computedIn['datang_awal_menit'];
        $points = $computedIn['points'];
        $denda = static::floatVal($computedIn['denda']);
        $keteranganDenda = $computedIn['keterangan_denda'];

        $penaltyService = new AttendancePenaltyService;

        $fields = Schema::getColumnListing('absensi_harian');
        $fieldSet = array_flip($fields);

        $rawRow = [
            'user_id' => $userId,
            'id_guru' => static::intVal($guru->id_guru),
            'tgl' => $tanggal,
            'jam_masuk' => $recordedTime,
            'lat_masuk' => $scanLoc['lat'] ?? null,
            'lng_masuk' => $scanLoc['lng'] ?? null,
            'lokasi_masuk_id' => $scanLoc['lokasi_id'] ?? null,
            'jarak_masuk' => 0,
            'foto_masuk' => null,
            'status_masuk' => $statusMasuk,
            'points' => $points,
            'denda' => $denda,
            'keterangan_denda' => $keteranganDenda,
            'keterangan' => 'Absen via QR Scanner Kiosk',
            'telat_menit' => $telatMenit,
            'datang_awal_menit' => $datangAwalMenit,
            'ip_address' => $this->request->ip(),
            'device_info' => substr((string) ($this->request->userAgent() ?? 'Kiosk QR'), 0, 150),
            'gps_accuracy' => ! empty($scanLoc['akurasi']) ? $scanLoc['akurasi'] : null,
            'is_mock_location' => 0,
            'is_wfh' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        $insertData = array_intersect_key($rawRow, $fieldSet);

        DB::beginTransaction();
        try {
            // Cap dihitung ulang DI DALAM transaksi dengan lock, tepat sebelum
            // tulis — sama seperti jalur face/QR guru — agar dua scan paralel
            // tidak sama-sama lolos cap. Baris existing dikecualikan agar
            // dendanya sendiri tidak ikut terhitung.
            if ($denda > 0) {
                $capped = $penaltyService->applyMonthlyCap($userId, $tanggal, $denda, $attSetting, $existing ? static::intVal($existing->id) : null, true);
                $denda = static::floatVal($capped['total']);
                if ($capped['capped']) {
                    $keteranganDenda = trim(($keteranganDenda ?? '').' '.AttendancePenaltyService::catatanCap(static::floatVal($attSetting->max_denda_bulan ?? 0)));
                }
                if (array_key_exists('denda', $insertData)) {
                    $insertData['denda'] = $denda;
                }
                if (array_key_exists('keterangan_denda', $insertData)) {
                    $insertData['keterangan_denda'] = $keteranganDenda;
                }
            }

            if ($existing) {
                $db->table('absensi_harian')->where('id', $existing->id)->update($insertData);
                $insertedId = static::intVal($existing->id);
            } else {
                $db->table('absensi_harian')->insert($insertData);
                $insertedId = (int) DB::getPdo()->lastInsertId();
            }
            DB::commit();

            try {
                GuruTerawalService::afterCheckIn($tanggal, $userId);
            } catch (\Throwable $e) {
                Log::error('Pengumuman guru terawal gagal: '.$e->getMessage());
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            if (self::isDuplicateKeyError($e)) {
                $existing = $db->table('absensi_harian')
                    ->where('user_id', $userId)
                    ->where('tgl', $tanggal)
                    ->first();
                $masukStr = strlen((string) ($existing->jam_masuk ?? $jam)) >= 16
                    ? substr((string) ($existing->jam_masuk ?? $jam), 11, 5)
                    : substr((string) ($existing->jam_masuk ?? $jam), 0, 5);

                return $this->response->json([
                    'status' => false,
                    'type' => 'already_in',
                    'role' => 'guru',
                    'message' => "{$guru->nama_guru} sudah absen masuk pukul {$masukStr}.",
                    'jam_masuk' => $masukStr,
                    'guru' => $this->formatGuruInfo($guru, $existing),
                ]);
            }
            throw $e;
        }

        // Sinkronisasi buku besar poin
        if ($insertedId > 0 && class_exists('\App\Models\PoinHistoryModel')) {
            try {
                (new PoinHistoryModel)->syncAttendancePoint($insertedId);
            } catch (\Throwable $e) {
                Log::error('[PresensiSiswaQr] sync poin guru: '.$e->getMessage());
            }
        }

        $resGuru = (object) array_merge((array) ($existing ?? []), $insertData);
        $waktuStr = substr(static::strVal($jam), 0, 5);

        $statusKet = ($statusMasuk === 'LATE') ? " (Terlambat {$telatMenit} mnt)" : ' (Tepat Waktu)';

        return $this->response->json([
            'status' => true,
            'type' => 'check_in',
            'role' => 'guru',
            'metode' => $source,
            'message' => "{$guru->nama_guru} berhasil absen masuk pukul {$waktuStr}{$statusKet}.",
            'jam_masuk' => $waktuStr,
            'guru' => $this->formatGuruInfo($guru, $resGuru),
        ]);
    }

    /**
     * Check-out harian guru via QR
     */
    /** @param array{lat?: float|int|null, lng?: float|int|null, akurasi?: int|float|null, lokasi_id?: int|null} $scanLoc */
    private function processGuruCheckOut(
        Connection $db, \stdClass $guru, ?\stdClass $existing, int $userId,
        string $tanggal, string $jam, string $recordedTime, array $scanLoc = [], string $source = 'qr'
    ): JsonResponse {
        if (! $existing || empty($existing->jam_masuk)) {
            return $this->response->json([
                'status' => false,
                'type' => 'not_in',
                'role' => 'guru',
                'message' => "{$guru->nama_guru} belum absen masuk hari ini.",
                'guru' => $this->formatGuruInfo($guru, null),
            ]);
        }

        if (! empty($existing->jam_pulang)) {
            $pulangStr = strlen(static::strVal($existing->jam_pulang)) >= 16
                ? substr(static::strVal($existing->jam_pulang), 11, 5)
                : substr(static::strVal($existing->jam_pulang), 0, 5);

            return $this->response->json([
                'status' => false,
                'type' => 'already_out',
                'role' => 'guru',
                'message' => "{$guru->nama_guru} sudah absen keluar/pulang pukul {$pulangStr}.",
                'jam_keluar' => $pulangStr,
                'guru' => $this->formatGuruInfo($guru, $existing),
            ]);
        }

        // --- WAJIB JURNAL SEBELUM PULANG ---
        // Gerbang yang sama dengan absen wajah dan QR di aplikasi guru. Tanpa
        // ini, kartu guru yang scan di kiosk bisa pulang tanpa satu jurnal pun.
        // Status dinas dikecualikan karena guru tidak mengajar di sekolah; WFH
        // tidak, sama seperti jalur guru. Hari libur tidak perlu diurus di sini
        // karena scanQr() sudah menolak seluruh scan lewat isHariLibur().
        $isDinasScan = WajibJurnalPulangService::isStatusDinas($existing->status_masuk ?? '');

        if (! $isDinasScan) {
            $gate = WajibJurnalPulangService::gate(
                static::intVal($guru->id_guru ?? 0),
                $tanggal,
                AttendancePolicy::setting(),
                $jam,
                static::strVal($guru->nama_guru ?? '')
            );

            if ($gate !== null) {
                // message = pesan lengkap (daftar sesi dibutuhkan operator di
                // gerbang); layar scanner membacakan versi pendek lewat TTS.
                return $this->response->json([
                    'status' => false,
                    'type' => 'jurnal_kurang',
                    'role' => 'guru',
                    'message' => $gate['message'],
                    'message_singkat' => $gate['message_singkat'],
                    'data' => $gate['data'],
                    'guru' => $this->formatGuruInfo($guru, $existing),
                ]);
            }
        }
        // --- END WAJIB JURNAL ---

        // --- START WAJIB PIKET SEBELUM PULANG (opt-in) ---
        if (! $isDinasScan) {
            $piketGate = WajibPiketPulangService::gate(
                static::intVal($guru->id_guru ?? 0),
                $tanggal,
                AttendancePolicy::setting(),
                static::strVal($guru->nama_guru ?? '')
            );

            if ($piketGate !== null && $piketGate['blocked']) {
                return $this->response->json([
                    'status' => false,
                    'type' => 'piket_belum_selesai',
                    'role' => 'guru',
                    'message' => $piketGate['message'],
                    'message_singkat' => $piketGate['message_singkat'],
                    'data' => $piketGate['data'],
                    'guru' => $this->formatGuruInfo($guru, $existing),
                ]);
            }
        }
        // --- END WAJIB PIKET ---

        // Resolusi jadwal kerja & shift untuk jam pulang
        $dayIso = (int) date('N', (strtotime(static::strVal($tanggal)) ?: time()));
        $jadwalHarian = null;
        if (Schema::hasTable('absensi_jadwal_kerja')) {
            $jadwalHarian = $db->table('absensi_jadwal_kerja')->where('hari', $dayIso)->first();
        }

        $attSetting = null;
        if (Schema::hasTable('absensi_setting')) {
            $attSetting = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
        }
        if (! $attSetting) {
            $attSetting = (object) [
                'jam_masuk' => '07:30:00',
                'jam_pulang' => '15:00:00',
                'grace_period' => 15,
                'denda_tier_1' => 100,
                'point_tier_1' => 1,
            ];
        }

        $shiftModel = new ShiftModel;
        $workSchedule = $shiftModel->getScheduleForUser($userId, $dayIso, $jadwalHarian, $attSetting);
        $jamPulangLimit = $workSchedule['jam_pulang'];

        $penaltyService = new AttendancePenaltyService;

        $curPoints = static::intVal($existing->points ?? 0);
        $curDenda = static::floatVal($existing->denda ?? 0.0);
        $curKet = static::strVal($existing->keterangan_denda ?? '');

        // Porsi pulang lewat AttendanceRecorder — proteksi DINAS/WFH dan
        // penahanan izin pulang awal ditegakkan di satu tempat (sama
        // seperti jalur face/QR dan NFC).
        $computedOut = (new AttendanceRecorder)->computeCheckout(
            $existing,
            $tanggal,
            static::strVal($recordedTime),
            $attSetting,
            $jamPulangLimit
        );
        $statusPulang = $computedOut['status_pulang'];
        $pulangCepatMenit = $computedOut['pulang_cepat_menit'];
        $pulangAkhirMenit = $computedOut['pulang_akhir_menit'];
        $isDinasRow = $computedOut['is_dinas'];
        if (! $computedOut['is_dinas']) {
            $curPoints += $computedOut['points_delta'];
            $curDenda += static::floatVal($computedOut['denda_delta']);
        }
        if (! empty($computedOut['keterangan_baru'])) {
            $curKet = trim($curKet.'; '.$computedOut['keterangan_baru']);
        }

        $fields = Schema::getColumnListing('absensi_harian');
        $fieldSet = array_flip($fields);

        // Cap bulanan juga berlaku untuk denda pulang awal. Jalur check-in di
        // atas sudah membatasi; tanpa ini total sebulan bisa melewati
        // max_denda_bulan dan angka tagihan tidak cocok lagi dengan yang
        // diterima bendahara. excludeId = baris ini sendiri, karena $curDenda
        // sudah memuat denda check-in yang tersimpan di baris yang sama.
        // Cap + tulis dalam satu transaksi dengan lock (sama seperti jalur
        // face/QR guru): baca-cap dan update atomik terhadap request lain.
        DB::beginTransaction();
        try {
            if ($curDenda > 0 && ! $isDinasRow) {
                $capped = $penaltyService->applyMonthlyCap($userId, $tanggal, $curDenda, $attSetting, static::intVal($existing->id), true);
                $curDenda = static::floatVal($capped['total']);
                if ($capped['capped']) {
                    $curKet = trim($curKet.' '.AttendancePenaltyService::catatanCap(static::floatVal($attSetting->max_denda_bulan ?? 0)));
                }
            }

            $rawUpdate = [
                'jam_pulang' => $recordedTime,
                'lat_pulang' => $scanLoc['lat'] ?? null,
                'lng_pulang' => $scanLoc['lng'] ?? null,
                'lokasi_pulang_id' => $scanLoc['lokasi_id'] ?? null,
                'jarak_pulang' => 0,
                'status_pulang' => $statusPulang,
                'pulang_cepat_menit' => $pulangCepatMenit,
                'pulang_akhir_menit' => $pulangAkhirMenit,
                'points' => $curPoints,
                'denda' => $curDenda,
                'keterangan_denda' => $curKet ?: null,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $updateData = array_intersect_key($rawUpdate, $fieldSet);

            $terupdate = $db->table('absensi_harian')
                ->where('id', $existing->id)
                ->whereNull('jam_pulang')
                ->update($updateData);

            // Guard 'jam_pulang IS NULL' berarti update bisa tidak mengenai apa pun
            // kalau scan paralel (dua perangkat, atau retry dari antrean offline)
            // sudah menulis pulang lebih dulu. Tanpa dicek, responsnya tetap
            // "berhasil" padahal denda/poin yang barusan dihitung tidak tersimpan.
            if ($terupdate === 0) {
                DB::rollBack();
                $setelah = $db->table('absensi_harian')->where('id', $existing->id)->first();
                $pulangTersimpan = $setelah && ! empty($setelah->jam_pulang)
                    ? (strlen(static::strVal($setelah->jam_pulang)) >= 16
                        ? substr(static::strVal($setelah->jam_pulang), 11, 5)
                        : substr(static::strVal($setelah->jam_pulang), 0, 5))
                    : null;

                return $this->response->json([
                    'status' => false,
                    'type' => 'already_out',
                    'role' => 'guru',
                    'message' => $pulangTersimpan
                        ? "{$guru->nama_guru} sudah absen keluar pukul {$pulangTersimpan}."
                        : "Absen keluar {$guru->nama_guru} tidak tersimpan; silakan ulangi.",
                    'jam_keluar' => $pulangTersimpan,
                    'guru' => $this->formatGuruInfo($guru, $setelah ?: $existing),
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Sinkron poin
        if (class_exists('\App\Models\PoinHistoryModel')) {
            try {
                (new PoinHistoryModel)->syncAttendancePoint($existing->id);
            } catch (\Throwable $e) {
            }
        }

        $resGuru = (object) array_merge((array) $existing, $updateData);
        $waktuStr = substr(static::strVal($jam), 0, 5);

        $statusKet = ($statusPulang === 'EARLY') ? " (Pulang lebih awal {$pulangCepatMenit} mnt)" : ' (Tepat Waktu)';

        return $this->response->json([
            'status' => true,
            'type' => 'check_out',
            'role' => 'guru',
            'metode' => $source,
            'message' => "{$guru->nama_guru} berhasil absen keluar pukul {$waktuStr}{$statusKet}.",
            'jam_keluar' => $waktuStr,
            'guru' => $this->formatGuruInfo($guru, $resGuru),
        ]);
    }

    /**
     * Format info ringkas guru untuk response JSON
     *
     * @return array<string, mixed>
     */
    private function formatGuruInfo(\stdClass $guru, ?\stdClass $presensi = null): array
    {
        $jamMasuk = null;
        if (! empty($presensi->jam_masuk)) {
            $jamMasuk = strlen(static::strVal($presensi->jam_masuk)) >= 16
                ? substr(static::strVal($presensi->jam_masuk), 11, 5)
                : substr(static::strVal($presensi->jam_masuk), 0, 5);
        }
        $jamKeluar = null;
        if (! empty($presensi->jam_pulang)) {
            $jamKeluar = strlen(static::strVal($presensi->jam_pulang)) >= 16
                ? substr(static::strVal($presensi->jam_pulang), 11, 5)
                : substr(static::strVal($presensi->jam_pulang), 0, 5);
        }

        return [
            'id_guru' => static::intVal($guru->id_guru),
            'nama' => static::strVal($guru->nama_guru),
            'nip' => static::strVal($guru->nip ?? ''),
            'kode_guru' => static::strVal($guru->kode_guru ?? ''),
            'jabatan' => 'GURU / GTK',
            'nama_kelas' => 'GURU / GTK',
            'role' => 'guru',
            'foto' => $this->resolveGuruAvatar($guru),
            'jam_masuk' => $jamMasuk,
            'jam_keluar' => $jamKeluar,
            'status' => $presensi ? ($presensi->status_masuk ?? 'HADIR') : null,
        ];
    }

    /** Resolusi URL foto guru */
    private function resolveGuruAvatar(\stdClass $guru): string
    {
        return AvatarService::tampilan(
            static::strVal($guru->foto ?? ''),
            static::strVal($guru->nama_guru ?? 'Guru'),
            '#7c3aed'
        );
    }
}
