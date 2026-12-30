<?php

namespace App\Http\Controllers\Guru;

use App\Http\Controllers\BaseController;
use App\Models\DashboardModel;
use App\Models\PiketModel;
use App\Models\PoinHistoryModel;
use App\Models\ShiftModel;
use App\Models\SiswaPresensiModel;
use App\Models\User;
use App\Services\AttendancePenaltyService;
use App\Services\AttendancePolicy;
use App\Services\AttendanceRecorder;
use App\Services\AvatarService;
use App\Services\GuruTerawalService;
use App\Services\PresensiSiswaSyncService;
use App\Services\WajibJurnalPulangService;
use App\Services\WajibPiketPulangService;
use App\Support\Geo;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PresensiSiswaQr
 * ─────────────────────────────────────────────────────────────────────────────
 * Mengelola absensi masuk/keluar siswa menggunakan QR Code Scanner (kamera).
 *
 * QR Card siswa dikodekan sebagai NIS atau NISN siswa.
 * Alur scan:
 *   1. Guru membuka /guru/presensi-siswa
 *   2. Kamera scan QR Code → nilai QR dikirim ke POST /guru/presensi-siswa/scan
 *   3. Controller cari siswa berdasarkan NIS/NISN, simpan check-in/check-out
 *   4. Response JSON dikembalikan untuk ditampilkan di UI
 */
class PresensiSiswaQrController extends BaseController
{
    protected DashboardModel $dashModel;

    protected SiswaPresensiModel $presensiModel;

    /** Cookie penanda perangkat kiosk yang sudah mendaftar dengan token. */
    private const KIOSK_GATE_COOKIE = 'qr_kiosk_gate';

    /**
     * Cache daftar perangkat kiosk per INSTANCE controller (per request).
     * Sengaja bukan static variable: static bertahan lintas-request dalam
     * satu proses PHP dan terbukti mencemari hasil antar-request di test
     * runner (dan berbahaya di Octane/RoadRunner kelak).
     *
     * @var array<int, \stdClass>|null
     */
    private ?array $perangkatCache = null;

    /**
     * Waktu scan dari antrean offline klien (unix timestamp) yang lolos
     * validasi ±10 menit saat scanQr dipanggil; null berarti pakai waktu
     * server. Di-set hanya di scanQr dan dibaca jalur pemrosesannya.
     */
    private ?int $waktuScanKlien = null;

    public function __construct()
    {
        parent::__construct();
        $this->dashModel = new DashboardModel;
        $this->presensiModel = new SiswaPresensiModel;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // OTORISASI & KEAMANAN HASH URL
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Helper pemetaan nama hari Indonesia
     */
    public static function getHariIndo(string $day): string
    {
        $map = [
            'Sunday' => 'Minggu',
            'Monday' => 'Senin',
            'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu',
            'Thursday' => 'Kamis',
            'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ];

        return $map[$day] ?? $day;
    }

    /**
     * Generate security hash untuk URL presensi siswa (valid per user per hari).
     * 32 hex chars (128-bit). Link lama 16-char tetap diterima saat validasi.
     */
    public static function generateHash(int $userId, ?string $date = null): string
    {
        $date = $date ?: date('Y-m-d');
        $key = static::strVal(config('app.key'));
        if ($key === '') {
            // Fail-closed: tanpa APP_KEY hash hanya bergantung pada userId
            // yang sekuensial sehingga bisa diforgi siapa pun. Jangan
            // pernah fallback ke salt konstanta yang tertulis di repo.
            Log::critical('[PresensiSiswaQr] APP_KEY kosong — hash presensi siswa tidak dapat dibuat.');

            return '';
        }
        $salt = 'Asia/Makassar'.$key;

        return substr(hash_hmac('sha256', "presensi-siswa:{$userId}:{$date}", $salt), 0, 32);
    }

    /**
     * Validasi security hash — hanya untuk hari ini.
     * Toleransi hari kemarin (jendela replay 24+ jam) dihapus: halaman yang
     * dibuka melewati tengah malam akan di-redirect dan menerima hash baru.
     * Terima format baru 32-char dan legacy 16-char (prefix) selama transisi.
     */
    public static function isValidHash(?string $hash, int $userId): bool
    {
        $hash = trim(static::strVal($hash ?? ''));
        if ($hash === '' || strlen(static::strVal($hash)) < 8 || strlen(static::strVal($hash)) > 64) {
            return false;
        }
        $expected = self::generateHash($userId);
        if (hash_equals($expected, $hash)) {
            return true;
        }
        // Legacy 16-char: prefix dari hash baru, hanya bila panjangnya tepat 16.
        if (strlen(static::strVal($hash)) === 16 && hash_equals(substr(static::strVal($expected), 0, 16), $hash)) {
            return true;
        }

        return false;
    }

    /**
     * Ambil hash dari request: header diutamakan (hindari tersimpan di URL/history),
     * fallback ke POST/GET untuk kompatibilitas.
     */
    protected function requestHash(): string
    {
        try {
            $h = trim((string) ($this->request->header('X-QR-Hash') ?? ''));
            if ($h !== '') {
                return $h;
            }
        } catch (\Throwable $e) {
        }

        return trim(static::strVal($this->request->input('h') ?? $this->request->query('h')
            ?? $this->request->input('token') ?? $this->request->query('token')));
    }

    /**
     * Token kiosk untuk jalur publik (/scanner).
     * SEMUA jalur publik wajib membawa token yang sama: header X-Kiosk-Token,
     * field `k` (POST/GET), atau cookie gerbang perangkat (lihat
     * pasangKioskGate()). Token kosong TIDAK lagi berarti "terbuka":
     * endpoint publik ditolak sampai admin mengisi tokennya.
     *
     * @return string|null pesan penolakan, atau null bila lolos
     */
    protected function checkKioskToken(): ?string
    {
        $expected = $this->tokenKioskDiset();
        if ($expected === null) {
            return 'Pengaturan kiosk tidak dapat dibaca. Coba lagi atau hubungi admin.';
        }
        if ($expected === '' && ! $this->adaPerangkatKioskAktif()) {
            return 'Token kiosk belum dikonfigurasi. Admin harus mengisi Token Kiosk QR di Pengaturan → Presensi atau membuat token perangkat kiosk sebelum scanner publik dapat dipakai.';
        }

        if ($this->kioskGateLolos($expected)) {
            return null;
        }

        try {
            Log::warning('[PresensiSiswaQr] kiosk token invalid ip={ip} uri={uri}', [
                'ip' => $this->request->ip(),
                'uri' => request()->path(),
            ]);
        } catch (\Throwable $e) {
        }

        return 'Token kiosk tidak valid. Hubungi admin untuk aktivasi perangkat ini.';
    }

    /**
     * Token yang dikonfigurasi admin.
     * - string  : token aktif
     * - ''      : belum diatur → jalur publik DITOLAK (fail-closed)
     * - null    : gagal membaca DB → jalur publik DITOLAK
     *
     * Sengaja TIDAK dipakai `setting()` biasa: halaman kiosk memuat setting
     * lengkap berkali-kali dan kolom ini harus tetap terbaca walau form
     * pengaturan belum pernah disimpan lagi setelah migrasi.
     */
    protected function tokenKioskDiset(): ?string
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('absensi_setting')) {
                return '';
            }
            if (! Schema::hasColumn('absensi_setting', 'qr_kiosk_token')) {
                return '';
            }
            $row = $db->table('absensi_setting')
                ->select('qr_kiosk_token')->orderBy('id', 'asc')->limit(1)->first();

            $token = trim(static::strVal($row->qr_kiosk_token ?? ''));
            if ($token === '') {
                // Sekali per request cycle: pengingat bahwa jalur publik kini
                // terkunci sampai admin mengisi token kiosk.
                static $sudahDilaporkan = false;
                if (! $sudahDilaporkan) {
                    $sudahDilaporkan = true;
                    Log::warning('[PresensiSiswaQr] qr_kiosk_token kosong — jalur scan publik ditolak sampai token diisi admin.');
                }
            }

            return $token;
        } catch (\Throwable $e) {
            // Fail-closed: tanpa token yang bisa diverifikasi, endpoint publik
            // tidak boleh menerima QR/NIS mentah.
            Log::error('[PresensiSiswaQr] gagal membaca qr_kiosk_token, jalur publik ditolak: '
                .$e->getMessage());

            return null;
        }
    }

    /**
     * Token yang dibawa request ini (header → field k → cookie gerbang).
     * Cookie kiosk membawa nilai turunan, bukan token aslinya, jadi berkas
     * cookie perangkat yang bocor tidak membocorkan rahasia yang dipakai admin
     * untuk mendaftarkan perangkat lain.
     */
    protected function tokenKioskDibawa(): string
    {
        try {
            $h = trim((string) $this->request->header('X-Kiosk-Token'));
            if ($h !== '') {
                return $h;
            }
        } catch (\Throwable $e) {
        }

        $langsung = trim(static::strVal($this->request->input('k') ?? $this->request->query('k')));
        if ($langsung !== '') {
            return $langsung;
        }

        try {
            return is_scalar($this->request->cookie(self::KIOSK_GATE_COOKIE)) ? trim((string) $this->request->cookie(self::KIOSK_GATE_COOKIE)) : '';
        } catch (\Throwable $e) {
        }

        return '';
    }

    /** Nilai turunan token untuk cookie gerbang (deterministik, tanpa penyimpanan). */
    public static function kioskGateVerifier(string $token): string
    {
        $key = static::strVal(config('app.key'));
        if ($key === '') {
            // Fail-closed, sama seperti generateHash(): tanpa APP_KEY
            // verifier akan dapat dihitung publik dari token yang bocor.
            return '';
        }

        return hash_hmac('sha256', 'kiosk-gate:'.$token, $key);
    }

    /**
     * Daftar perangkat kiosk aktif (token per-perangkat). Hasilnya
     * di-cache per request; kegagalan baca = daftar kosong (fail-closed
     * untuk jalur perangkat, token bersama tetap berlaku terpisah).
     *
     * @return array<int, \stdClass>
     */
    protected function perangkatKioskAktif(): array
    {
        if ($this->perangkatCache !== null) {
            return $this->perangkatCache;
        }

        try {
            if (! Schema::hasTable('kiosk_devices')) {
                return $this->perangkatCache = [];
            }

            return $this->perangkatCache = DB::table('kiosk_devices')
                ->select('id', 'nama', 'token_hash', 'aktif')
                ->where('aktif', 1)
                ->get()->all();
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr] gagal membaca perangkat kiosk: '.$e->getMessage());

            return $this->perangkatCache = [];
        }
    }

    protected function adaPerangkatKioskAktif(): bool
    {
        return $this->perangkatKioskAktif() !== [];
    }

    /** Perangkat aktif yang cocok dengan token asli yang dibawa request. */
    protected function perangkatDariToken(string $raw): ?\stdClass
    {
        if (trim($raw) === '') {
            return null;
        }
        $hash = hash('sha256', $raw);
        foreach ($this->perangkatKioskAktif() as $device) {
            if (hash_equals((string) $device->token_hash, $hash)) {
                return $device;
            }
        }

        return null;
    }

    /** Verifier cookie gerbang untuk satu perangkat (diturunkan dari token_hash tersimpan). */
    public static function verifierPerangkat(string $tokenHash): string
    {
        $key = static::strVal(config('app.key'));
        if ($key === '') {
            return '';
        }

        return hash_hmac('sha256', 'kiosk-device:'.$tokenHash, $key);
    }

    /**
     * Timestamp client_at dari outbox offline yang masih masuk akal
     * (selisih ≤10 menit dari waktu server). Di luar itu diabaikan dan
     * scan dicatat dengan waktu server — klien tidak bisa memundurkan
     * atau memajukan catatan presensi secara bebas.
     */
    private function validatedClientTimestamp(): ?int
    {
        $raw = trim(static::strVal($this->request->input('client_at') ?? $this->request->input('client_time') ?? ''));
        if ($raw === '') {
            return null;
        }
        $ts = strtotime($raw);
        if ($ts === false || abs(time() - $ts) > 600) {
            return null;
        }

        return $ts;
    }

    private function jamScan(): string
    {
        return $this->waktuScanKlien !== null ? date('H:i:s', $this->waktuScanKlien) : date('H:i:s');
    }

    private function recordedTimeScan(): string
    {
        return $this->waktuScanKlien !== null ? date('Y-m-d H:i:s', $this->waktuScanKlien) : date('Y-m-d H:i:s');
    }

    private function tandaiPerangkatDipakai(int $id): void
    {
        try {
            DB::table('kiosk_devices')->where('id', $id)->update(['last_used_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr] gagal mencatat pemakaian perangkat kiosk: '.$e->getMessage());
        }
    }

    protected function kioskGateLolos(string $expected): bool
    {
        $dibawa = $this->tokenKioskDibawa();
        if ($dibawa === '') {
            return false;
        }
        if ($expected !== '' && hash_equals($expected, $dibawa)) {
            return true;
        }
        if ($expected !== '' && hash_equals(self::kioskGateVerifier($expected), $dibawa)) {
            return true;
        }

        // Token per-perangkat: token asli, atau cookie verifier turunannya.
        $device = $this->perangkatDariToken($dibawa);
        if ($device !== null) {
            $this->tandaiPerangkatDipakai((int) $device->id);

            return true;
        }
        foreach ($this->perangkatKioskAktif() as $candidate) {
            if (hash_equals(self::verifierPerangkat((string) $candidate->token_hash), $dibawa)) {
                $this->tandaiPerangkatDipakai((int) $candidate->id);

                return true;
            }
        }

        return false;
    }

    /**
     * Daftarkan perangkat kiosk: simpan verifier token di cookie HttpOnly.
     * Nilai cookienya bukan token aslinya, jadi riwayat browser atau berkas
     * cookie perangkat tidak membocorkan rahasia yang dipakai admin untuk
     * mendaftarkan perangkat lain.
     */
    protected function pasangKioskGate(Response|JsonResponse|RedirectResponse $response, string $token): void
    {
        // Token perangkat → verifier per-perangkat (bisa dicabut per alat
        // tanpa mematikan kiosk lain); token bersama → verifier lama.
        $device = $this->perangkatDariToken($token);
        if ($device !== null) {
            $this->tandaiPerangkatDipakai((int) $device->id);
        }
        $cookieValue = $device !== null
            ? self::verifierPerangkat((string) $device->token_hash)
            : self::kioskGateVerifier($token);

        $response->cookie(
            self::KIOSK_GATE_COOKIE,
            $cookieValue,
            // 7 hari, bukan 30: cookie gerbang adalah kredensial bearer
            // setara token. Perangkat kiosk terdaftar ulang lewat ?k= /
            // form kunci sebelum kedaluwarsa bila masih dipakai.
            7 * 24 * 60,
            '/',
            null,
            $this->request->isSecure(),
            true,
            false,
            'Lax'
        );
    }

    /** URL halaman kiosk untuk kelas ini (tanpa token di query string). */
    protected function urlKiosk(?int $idKelas = null): string
    {
        $path = str_contains(request()->path(), 'kiosk') ? 'kiosk' : 'scanner';
        $id = static::intVal($idKelas ?? 0);
        if ($id > 0) {
            $path .= '/'.$id;
        }

        return url($path);
    }

    /** Samarkan identifier untuk log (hindari NIS penuh di file log). */
    protected static function maskQrForLog(string $qr): string
    {
        $qr = trim(static::strVal($qr));
        $len = strlen(static::strVal($qr));
        if ($len <= 4) {
            return str_repeat('*', max($len, 0));
        }

        return substr(static::strVal($qr), 0, 2).str_repeat('*', $len - 4).substr(static::strVal($qr), -2);
    }

    /**
     * Dapatkan URL resmi dengan hash untuk user tertentu
     */
    public static function getHashedUrl(?int $idKelas = null, ?int $userId = null): string
    {
        if (! $userId) {
            $userId = (int) (auth()->id() ?? 0);
        }
        $hash = self::generateHash($userId);
        $path = 'guru/presensi-siswa';
        if ($idKelas && static::intVal($idKelas) > 0) {
            $path .= '/kelas/'.static::intVal($idKelas);
        }

        return url($path.'?h='.$hash);
    }

    /**
     * Periksa apakah pengguna yang login adalah Admin, Kepala Sekolah, Guru Piket, atau Wali Kelas
     * Mengembalikan array dengan info otorisasi.
     * Wali kelas hanya diberi akses terbatas pada kelas perwaliannya (wali_kelas = [id_kelas...]).
     *
     * @return array{authorized: bool, is_admin: bool, is_kepsek: bool, is_piket: bool, is_wali: bool, wali_kelas: array<int, int>, user: ?User, guru: ?\stdClass, reason: string, message: string}
     */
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

    public function index(?int $idKelas = null): mixed
    {
        // 1. Otorisasi: HANYA Admin, Kepala Sekolah, Guru Piket, dan Wali Kelas
        $auth = $this->checkAuthorization();
        if (! $auth['authorized']) {
            if ($auth['reason'] === 'unauthenticated') {
                return redirect()->to('auth')->with('error', $auth['message']);
            }
            $roleRaw = $this->authUserModel()?->role;
            $roleName = strtolower(trim((string) ($this->authUserModel()?->role_name ?? '')));
            $isGuruRole = $roleName !== '' ? $roleName === 'guru' : (int) ($roleRaw ?? 0) === 2;
            $target = $isGuruRole ? 'presensi' : 'dashboard';
            session()->flash('error', $auth['message']);

            return redirect()->to($target)->with('error', $auth['message']);
        }

        $user = $auth['user'];
        $isAdmin = $auth['is_admin'];
        $isKepsek = $auth['is_kepsek'];
        $isPiket = $auth['is_piket'];
        $isWali = $auth['is_wali'];
        $waliKelas = array_values(array_unique(array_map(static fn ($v): int => static::intVal($v), (array) ($auth['wali_kelas']))));
        $guru = $auth['guru'];
        $selectedKelasId = $idKelas !== null ? static::intVal($idKelas) : 0;

        // 1b. Wali kelas dikunci pada kelas perwaliannya — tolak / paksa scope sejak URL
        if ($isWali && ! empty($waliKelas)) {
            if ($selectedKelasId > 0 && ! in_array($selectedKelasId, $waliKelas, true)) {
                $selectedKelasId = $waliKelas[0];
                $params = $this->request->query();
                unset($params['h'], $params['token']);
                $params['h'] = self::generateHash(static::intVal($user?->id));

                return redirect()->to(url('guru/presensi-siswa/kelas/'.$selectedKelasId.'?'.http_build_query($params)));
            }
            if ($selectedKelasId <= 0) {
                $selectedKelasId = $waliKelas[0];
            }
        }

        // 2. Hash Pengaman pada URL
        $validHash = self::generateHash(static::intVal($user?->id));
        $urlHash = trim((string) ($this->request->query('h') ?? $this->request->query('token') ?? ''));

        // Jika hash belum ada di URL atau tidak cocok, redirect ke URL dengan hash resmi
        if (! self::isValidHash($urlHash, static::intVal($user?->id))) {
            $path = 'guru/presensi-siswa'.($selectedKelasId ? '/kelas/'.$selectedKelasId : '');
            $params = $this->request->query();
            unset($params['h'], $params['token']);
            $params['h'] = $validHash;

            return redirect()->to(url($path.'?'.http_build_query($params)));
        }

        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        // Nama guru pencatat / petugas
        $namaGuruRaw = $guru?->nama_guru;
        $firstNameRaw = $user?->first_name;
        $namaGuru = $namaGuruRaw ?? ($firstNameRaw ?? ($isAdmin ? 'Administrator' : ($isKepsek ? 'Kepala Sekolah' : ($isWali ? 'Wali Kelas' : 'Guru Piket'))));

        // Tanggal & kelas terpilih
        $tanggal = date('Y-m-d');
        $stats = $this->getStatsHariIni($tanggal, $selectedKelasId ?: null);

        // Daftar kelas aktif untuk dropdown
        $kelasList = collect();
        try {
            $db = DB::connection();
            $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
            if ($tp && $smt) {
                $builder->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt);
            }
            $kelasList = $builder->orderBy('nama_kelas', 'asc')->get();
            if ($kelasList->isEmpty()) {
                $kelasList = $db->table('master_kelas')
                    ->select('id_kelas', 'nama_kelas')
                    ->orderBy('nama_kelas', 'asc')
                    ->get();
            }
        } catch (\Throwable $e) {
            $kelasList = collect();
        }

        // Wali kelas hanya melihat kelas perwaliannya di dropdown
        if ($isWali && ! empty($waliKelas)) {
            $kelasList = collect($kelasList)->filter(static function ($k) use ($waliKelas) {
                return in_array(static::intVal($k->id_kelas ?? 0), $waliKelas, true);
            })->values();
        }

        $petugasLabel = $isAdmin ? 'Administrator' : ($isKepsek ? 'Kepala Sekolah' : ($isWali ? 'Wali Kelas' : 'Guru Piket'));
        $titleRole = $isAdmin ? 'Admin' : ($isKepsek ? 'Kepala Sekolah' : ($isWali ? 'Wali Kelas' : 'Guru Piket'));

        $data = [
            'user' => $user,
            'isLoggedIn' => true,
            'setting' => $setting,
            'namaGuru' => $namaGuru,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tanggal' => $tanggal,
            'stats' => $stats,
            'kelasList' => $kelasList,
            'selectedKelas' => $selectedKelasId,
            'judul' => 'Presensi Siswa QR Code',
            'subjudul' => 'Khusus Petugas Piket, Wali Kelas, Kepala Sekolah & Administrator',
            'title' => 'Presensi Siswa QR | '.$titleRole,
            'hash' => $validHash,
            'token' => $validHash,
            'scan_url' => url('guru/presensi-siswa/scan'),
            'history_url' => url('guru/presensi-siswa/history'),
            'is_admin' => $isAdmin,
            'is_kepsek' => $isKepsek,
            'is_piket' => $isPiket,
            'is_wali' => $isWali,
            'wali_kelas' => $waliKelas,
            'petugas_label' => $petugasLabel,
            'mode_tab' => $this->getModeTabState($tanggal),
        ];

        // Satu URL dua tampilan: desktop → versi kiosk, HP → versi mobile
        if (! $this->wantMobileView()) {
            $data['title'] = 'Scanner QR Siswa Desktop | '.($setting->nama_sekolah ?? 'Presensi & KBM');

            return view('admin.presensi.scanner_siswa_desktop', $data);
        }

        return view('members.guru.presensi_siswa_qr', $data);
    }

    /**
     * Deteksi perangkat mobile via User-Agent dan Client Hints.
     * Bisa dioverride paksa via ?view=desktop|mobile (misal untuk uji coba).
     */
    private function wantMobileView(): bool
    {
        $req = request();
        $force = strtolower(trim(static::strVal($req->input('view') ?? $req->query('view'))));
        if ($force === 'mobile') {
            return true;
        }
        if ($force === 'desktop') {
            return false;
        }

        // 1. Client Hints (Chrome/Edge/browser modern di Android/iOS mengirim ?1)
        if ($req->header('sec-ch-ua-mobile') === '?1') {
            return true;
        }

        // 2. Deteksi regex pada User-Agent string
        $ua = (string) ($req->userAgent() ?? '');
        if ($ua === '') {
            return false;
        }

        return (bool) preg_match('/(android|iphone|ipad|ipod|mobile|blackberry|iemobile|opera mini|webos)/i', $ua);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HALAMAN SCANNER QR DESKTOP (ADMIN / KIOSK / PETUGAS)
    // Otomatis tampilkan versi mobile bila dibuka dari HP.
    // ─────────────────────────────────────────────────────────────────────────

    public function desktop(?int $idKelas = null): mixed
    {
        $isLoggedIn = $this->isLoggedIn();

        // ── Gerbang kiosk publik ─────────────────────────────────────────
        // Halaman ini dulu satu-satunya jalur publik yang TIDAK memeriksa
        // token: siapa pun bisa memuatnya dan melihat daftar kelas, statistik
        // kehadiran, dan identitas sekolah, walau scan & history sudah terkunci.
        // Perangkat yang sudah mendaftar terbawa cookie gerbang, jadi kiosk
        // tidak perlu mengetik token ulang tiap reload.
        $tokenKiosk = ($isLoggedIn && ! $this->inGroup('siswa')) ? '' : $this->tokenKioskDiset();
        $gateBaru = false;
        $isStaf = $isLoggedIn && ! $this->inGroup('siswa');
        $adaKredensial = ($tokenKiosk !== null && $tokenKiosk !== '') || (! $isStaf && $this->adaPerangkatKioskAktif());
        if (! $isStaf && ! $adaKredensial) {
            return $this->response->statusCode($tokenKiosk === null ? 503 : 403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                'judul' => 'Scanner Publik Belum Diaktifkan',
                'action' => $this->urlKiosk($idKelas),
                'pesan' => $tokenKiosk === null
                    ? 'Pengaturan kiosk tidak dapat dibaca. Coba lagi beberapa saat.'
                    : 'Admin belum mengisi Token Kiosk QR (Pengaturan → Presensi) maupun token perangkat kiosk. Scanner publik sengaja dikunci sampai kredensial diisi.',
            ]));
        }
        if ($adaKredensial) {
            $tokenUrl = trim((string) ($this->request->query('k') ?? ''));
            if ($tokenUrl !== '' && (($tokenKiosk !== null && $tokenKiosk !== '' && hash_equals($tokenKiosk, $tokenUrl)) || $this->perangkatDariToken($tokenUrl) !== null)) {
                $gateBaru = true;
            } elseif (! $this->kioskGateLolos($tokenKiosk ?? '')) {
                return $this->response->statusCode(403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                    'judul' => 'Scanner QR Terkunci',
                    'action' => $this->urlKiosk($idKelas),
                    'pesan' => static::strVal(session()->get('kiosk_kunci_gagal')),
                ]));
            }
        }

        $user = $isLoggedIn ? $this->getUser() : null;
        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        // Nama petugas pencatat / admin
        $namaGuru = '';
        if ($user) {
            try {
                $db = DB::connection();
                $guruRow = $db->table('master_guru')
                    ->select('nama_guru')
                    ->where('id_user', $user->id)
                    ->first();
                $namaGuruRaw = $guruRow?->nama_guru;
                $firstNameRaw = $user->first_name;
                $namaGuru = $namaGuruRaw ?? ($firstNameRaw ?? 'Administrator');
            } catch (\Throwable $e) {
                $namaGuru = $user->first_name ?? 'Administrator';
            }
        } else {
            $namaGuru = 'Petugas Scanner (Kiosk)';
        }

        $tanggal = date('Y-m-d');
        $selectedKelasId = $idKelas !== null ? static::intVal($idKelas) : 0;
        if ($selectedKelasId > 0) {
            try {
                $exists = DB::connection()->table('master_kelas')
                    ->where('id_kelas', $selectedKelasId)->count() > 0;
                if (! $exists) {
                    $selectedKelasId = 0;
                }
            } catch (\Throwable $e) {
                $selectedKelasId = 0;
            }
        }
        $stats = $this->getStatsHariIni($tanggal, $selectedKelasId ?: null);

        // Daftar kelas aktif untuk filter dropdown
        $kelasList = collect();
        try {
            $db = DB::connection();
            $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
            if ($tp && $smt) {
                $builder->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt);
            }
            $kelasList = $builder->orderBy('nama_kelas', 'asc')->get();
            if ($kelasList->isEmpty()) {
                $kelasList = $db->table('master_kelas')
                    ->select('id_kelas', 'nama_kelas')
                    ->orderBy('nama_kelas', 'asc')
                    ->get();
            }
        } catch (\Throwable $e) {
            $kelasList = collect();
        }

        // Jendela operasional scan untuk badge kiosk (ringan, best-effort)
        $qrWindow = null;
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_setting')) {
                $ar = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
                if ($ar && static::intVal($ar->qr_scan_aktif ?? 0) === 1) {
                    $qrWindow = substr(static::strVal($ar->qr_scan_mulai ?? '05:30:00'), 0, 5)
                        .'–'.substr(static::strVal($ar->qr_scan_selesai ?? '18:00:00'), 0, 5);
                }
            }
        } catch (\Throwable $e) {
        }

        $data = [
            'user' => $user,
            'isLoggedIn' => $isLoggedIn,
            'setting' => $setting,
            'namaGuru' => $namaGuru,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tanggal' => $tanggal,
            'stats' => $stats,
            'kelasList' => $kelasList,
            'selectedKelas' => $selectedKelasId,
            'qr_window' => $qrWindow,
            'judul' => 'Scanner QR Siswa (Desktop)',
            'subjudul' => 'Presensi Siswa QR Code & Barcode Scanner Desktop',
            'title' => 'Scanner QR Siswa Desktop | '.($setting->nama_sekolah ?? 'Presensi & KBM'),
            // Kiosk publik (/scanner): tanpa login & tanpa hash — samakan dengan
            // view desktop yang memakai endpoint scanner/* (tanpa otorisasi).
            'hash' => '',
            'token' => '',
            'scan_url' => url('scanner/scan'),
            'history_url' => url('scanner/history'),
            'mode_tab' => $this->getModeTabState($tanggal),
        ];

        // Satu URL dua tampilan: HP → versi mobile, desktop → versi kiosk
        if ($this->wantMobileView()) {
            $data['title'] = 'Scan QR Presensi Siswa | '.($setting->nama_sekolah ?? 'Presensi & KBM');
            // lewat helper lalu tempelkan sebagai body response.
            $response = $this->response->body(view('members.guru.presensi_siswa_qr', $data));
        } else {
            $response = $this->response->body(view('admin.presensi.scanner_siswa_desktop', $data));
        }

        if ($gateBaru) {
            // Token datang lewat URL sekali untuk mendaftarkan perangkat.
            // Halaman view membuang ?k= dari address bar (lihat skripnya),
            // jadi token tidak tertinggal di riwayat browser kiosk.
            $this->pasangKioskGate($response, is_scalar($this->request->query('k')) ? trim((string) $this->request->query('k')) : '');
        }

        return $response;
    }

    /**
     * HALAMAN KIOSK KHUSUS RFID / NFC (SISWA & GURU)
     * Didesain khusus untuk terminal / tablet kiosk RFID & USB reader tanpa kamera.
     */
    public function kioskRfid(?int $idKelas = null): mixed
    {
        $isLoggedIn = $this->isLoggedIn();

        $tokenKiosk = ($isLoggedIn && ! $this->inGroup('siswa')) ? '' : $this->tokenKioskDiset();
        $gateBaru = false;
        $isStaf = $isLoggedIn && ! $this->inGroup('siswa');
        $adaKredensial = ($tokenKiosk !== null && $tokenKiosk !== '') || (! $isStaf && $this->adaPerangkatKioskAktif());
        if (! $isStaf && ! $adaKredensial) {
            return $this->response->statusCode($tokenKiosk === null ? 503 : 403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                'judul' => 'Kiosk RFID / NFC Belum Diaktifkan',
                'action' => $this->urlKiosk($idKelas),
                'pesan' => $tokenKiosk === null
                    ? 'Pengaturan kiosk tidak dapat dibaca. Coba lagi beberapa saat.'
                    : 'Admin belum mengisi Token Kiosk QR (Pengaturan → Presensi) maupun token perangkat kiosk. Kiosk publik sengaja dikunci sampai kredensial diisi.',
            ]));
        }
        if ($adaKredensial) {
            $tokenUrl = trim((string) ($this->request->query('k') ?? ''));
            if ($tokenUrl !== '' && (($tokenKiosk !== null && $tokenKiosk !== '' && hash_equals($tokenKiosk, $tokenUrl)) || $this->perangkatDariToken($tokenUrl) !== null)) {
                $gateBaru = true;
            } elseif (! $this->kioskGateLolos($tokenKiosk ?? '')) {
                return $this->response->statusCode(403)->body(view('admin.presensi.scanner_kiosk_kunci', [
                    'judul' => 'Kiosk RFID / NFC Terkunci',
                    'action' => $this->urlKiosk($idKelas),
                    'pesan' => static::strVal(session()->get('kiosk_kunci_gagal')),
                ]));
            }
        }

        $user = $isLoggedIn ? $this->getUser() : null;
        $setting = $this->getSettingRow();
        $tp = DB::table('master_tp')->where('active', 1)->first();
        $smt = DB::table('master_smt')->where('active', 1)->first();

        $namaGuru = '';
        if ($user) {
            try {
                $db = DB::connection();
                $guruRow = $db->table('master_guru')
                    ->select('nama_guru')
                    ->where('id_user', $user->id)
                    ->first();
                $namaGuruRaw = $guruRow?->nama_guru;
                $firstNameRaw = $user->first_name;
                $namaGuru = $namaGuruRaw ?? ($firstNameRaw ?? 'Administrator');
            } catch (\Throwable $e) {
                $namaGuru = $user->first_name ?? 'Administrator';
            }
        } else {
            $namaGuru = 'Terminal Kiosk RFID';
        }

        $tanggal = date('Y-m-d');
        $selectedKelasId = $idKelas !== null ? static::intVal($idKelas) : 0;
        if ($selectedKelasId > 0) {
            try {
                $exists = DB::connection()->table('master_kelas')
                    ->where('id_kelas', $selectedKelasId)->count() > 0;
                if (! $exists) {
                    $selectedKelasId = 0;
                }
            } catch (\Throwable $e) {
                $selectedKelasId = 0;
            }
        }
        $stats = $this->getStatsHariIni($tanggal, $selectedKelasId ?: null);

        $kelasList = collect();
        try {
            $db = DB::connection();
            $builder = $db->table('master_kelas')->select('id_kelas', 'nama_kelas');
            if ($tp && $smt) {
                $builder->where('id_tp', $tp->id_tp)->where('id_smt', $smt->id_smt);
            }
            $kelasList = $builder->orderBy('nama_kelas', 'asc')->get();
            if ($kelasList->isEmpty()) {
                $kelasList = $db->table('master_kelas')
                    ->select('id_kelas', 'nama_kelas')
                    ->orderBy('nama_kelas', 'asc')
                    ->get();
            }
        } catch (\Throwable $e) {
            $kelasList = collect();
        }

        $qrWindow = null;
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_setting')) {
                $ar = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
                if ($ar && static::intVal($ar->qr_scan_aktif ?? 0) === 1) {
                    $qrWindow = substr(static::strVal($ar->qr_scan_mulai ?? '05:30:00'), 0, 5)
                        .'–'.substr(static::strVal($ar->qr_scan_selesai ?? '18:00:00'), 0, 5);
                }
            }
        } catch (\Throwable $e) {
        }

        $data = [
            'user' => $user,
            'isLoggedIn' => $isLoggedIn,
            'setting' => $setting,
            'namaGuru' => $namaGuru,
            'tp_active' => $tp,
            'smt_active' => $smt,
            'tanggal' => $tanggal,
            'stats' => $stats,
            'kelasList' => $kelasList,
            'selectedKelas' => $selectedKelasId,
            'qr_window' => $qrWindow,
            'judul' => 'Kiosk Presensi RFID & NFC',
            'subjudul' => 'Terminal Presensi Mandiri Kartu RFID & NFC Siswa & Guru',
            'title' => 'Kiosk RFID & NFC | '.($setting->nama_sekolah ?? 'Presensi'),
            'hash' => '',
            'token' => '',
            'scan_url' => url('scanner/scan'),
            'history_url' => url('scanner/history'),
            'mode_tab' => $this->getModeTabState($tanggal),
        ];

        $response = $this->response->body(view('admin.presensi.kiosk_rfid', $data));

        if ($gateBaru) {
            $this->pasangKioskGate($response, is_scalar($this->request->query('k')) ? trim((string) $this->request->query('k')) : '');
        }

        return $response;
    }

    /**
     * Pendaftaran perangkat kiosk lewat form di halaman terkunci.
     * Token dikirim sebagai POST supaya tidak tertinggal di riwayat URL.
     */
    public function unlockKiosk(?int $idKelas = null): mixed
    {
        $target = $this->urlKiosk($idKelas);
        $tokenKiosk = $this->tokenKioskDiset();

        if ($tokenKiosk === null) {
            return redirect()->to($target)->with('kiosk_kunci_gagal', 'Pengaturan kiosk tidak dapat dibaca. Coba lagi beberapa saat.');
        }
        if ($tokenKiosk === '' && ! $this->adaPerangkatKioskAktif()) {
            return redirect()->to($target)->with('kiosk_kunci_gagal', 'Token kiosk belum diatur admin. Scanner publik belum dapat diaktifkan.');
        }

        $token = trim(static::strVal($this->request->input('k') ?? ''));
        $lolosShared = $tokenKiosk !== '' && hash_equals($tokenKiosk, $token);
        if ($token === '' || (! $lolosShared && $this->perangkatDariToken($token) === null)) {
            try {
                Log::warning('[PresensiSiswaQr] percobaan buka kunci kiosk gagal ip={ip}', [
                    'ip' => $this->request->ip(),
                ]);
            } catch (\Throwable $e) {
            }

            return redirect()->to($target)->with('kiosk_kunci_gagal', 'Token tidak cocok. Periksa kembali dengan admin.');
        }

        $response = redirect()->to($target);
        $this->pasangKioskGate($response, $token);

        return $response;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Proses hasil scan QR
    // POST: qr_value, mode (masuk|keluar), id_kelas (opsional)
    // ─────────────────────────────────────────────────────────────────────────

    public function scanQr(): mixed
    {
        // Rate limit: kiosk bersama 1 IP — 240/menit (~4 scan/detik) agar antrean padat tak terblokir
        try {

            if ($this->throttleCheck('qrscan_'.md5((string) $this->request->ip()), 240, 60) === false) {
                return $this->response->statusCode(429)->json([
                    'status' => false, 'type' => 'error',
                    'message' => 'Terlalu banyak scan. Tunggu sebentar lalu coba lagi.',
                ]);
            }
        } catch (\Throwable $e) {
            // Throttler tak tersedia (mis. kurang ekstensi) → lanjut tanpa batas
        }

        // Otorisasi & validasi hash jika dipanggil dari /guru/presensi-siswa atau /presensi-siswa
        $uriStr = request()->path();
        $auth = null;
        if (strpos($uriStr, 'presensi-siswa') !== false) {
            $auth = $this->checkAuthorization();
            if (! $auth['authorized']) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'type' => 'error',
                    'message' => $auth['message'],
                ]);
            }
            $hash = $this->requestHash();
            if (! self::isValidHash($hash, static::intVal($auth['user']?->id))) {
                try {
                    Log::warning('[PresensiSiswaQr::scanQr] hash invalid ip={ip} user={u}', ['ip' => $this->request->ip(), 'u' => static::intVal($auth['user']?->id)]);
                } catch (\Throwable $e) {
                }

                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'type' => 'error',
                    'message' => 'Token keamanan (hash) tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.',
                ]);
            }
        } elseif ($this->isLoggedIn()) {
            // User yang sudah login TIDAK boleh melewati gerbang hanya
            // karena punya sesi. Siswa ditolak eksplisit; staf wajib lolos
            // checkAuthorization() (admin/kepsek/piket/wali) — atau membawa
            // token kiosk perangkat yang sah (kiosk yang dioperasikan akun
            // staf). $auth terisi agar pembatasan wali kelas di bawah aktif
            // juga pada jalur publik.
            if ($this->inGroup('siswa')) {
                return $this->response->statusCode(403)->json([
                    'status' => false, 'type' => 'error',
                    'message' => 'Akun siswa tidak dapat mencatat presensi melalui scanner.',
                ]);
            }
            $auth = $this->checkAuthorization();
            if (! $auth['authorized']) {
                $kioskMsg = $this->checkKioskToken();
                if ($kioskMsg !== null) {
                    return $this->response->statusCode(403)->json([
                        'status' => false, 'type' => 'error',
                        'message' => $auth['message'] !== '' ? $auth['message'] : $kioskMsg,
                    ]);
                }
                $auth = null; // lolos sebagai perangkat kiosk, bukan staf
            }
        } else {
            // Tamu (/scanner publik): wajib membawa token yang diatur admin.
            $kioskMsg = $this->checkKioskToken();
            if ($kioskMsg !== null) {
                return $this->response->statusCode(403)->json([
                    'status' => false, 'type' => 'error', 'message' => $kioskMsg,
                ]);
            }
        }

        $rawQr = trim(static::strVal($this->request->input('qr_value') ?? ''));
        // Scanner kadang menambahkan newline/spasi — ambil token pertama saja.
        $rawQr = preg_split('/\s+/', $rawQr, 2)[0] ?? '';
        $qrValue = mb_substr(trim(static::strVal($rawQr)), 0, 50);
        $mode = strtolower(trim(static::strVal($this->request->input('mode') ?? 'masuk')));
        $idKelas = static::intVal($this->request->input('id_kelas') ?? 0);
        $this->waktuScanKlien = $this->validatedClientTimestamp();
        $tanggal = $this->waktuScanKlien !== null ? date('Y-m-d', $this->waktuScanKlien) : date('Y-m-d');

        // ── RFID ────────────────────────────────────────────────────────
        // RFID reader (USB keyboard wedge / Wiegand via ponte) mengirim
        // UID kartu sebagai rfid_value. Jika dikirim, gunakan sebagai
        // identifier utama dan abaikan qr_value.
        $rfidValue = trim(static::strVal($this->request->input('rfid_value') ?? ''));
        $rfidValue = preg_split('/\s+/', $rfidValue, 2)[0] ?? '';
        $useRfid = $rfidValue !== '';

        if ($useRfid) {
            // Nomor yang sama berlaku untuk semua perangkat: kartu RFID
            // (nomor_rfid), QR cetak, dan tembakan USB scanner diresolusi
            // dengan urutan lookup yang identik — nomor_rfid → NIS → NISN → id.
            $siswa = $this->findSiswaByRfid($rfidValue) ?? $this->findSiswaByQr($rfidValue);
            if ($siswa) {
                $metode = (! empty($siswa->nomor_rfid) && strcasecmp(trim(static::strVal($siswa->nomor_rfid)), $rfidValue) === 0)
                    ? 'rfid' : 'qr';
                // Validasi geofence & jam operasional sebelum proses siswa.
                $lat = static::floatVal($this->request->input('lat'));
                $lng = static::floatVal($this->request->input('lng'));
                $accuracy = static::floatVal($this->request->input('accuracy'));
                $geoCheck = $this->checkScanLokasi($lat, $lng, $accuracy);
                if (! $geoCheck['ok']) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $geoCheck['message']]);
                }
                $scanLoc = ['lat' => $geoCheck['lat'], 'lng' => $geoCheck['lng'], 'akurasi' => $geoCheck['accuracy'], 'lokasi_id' => $geoCheck['lokasi_id']];

                if ($liburMsg = $this->isHariLibur($tanggal)) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $liburMsg]);
                }
                if (($winMsg = $this->isOutsideScanWindow($mode)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $winMsg]);
                }

                $idGuru = $this->resolveGuruId();
                $db = DB::connection();
                $jam = $this->jamScan();

                // Lookup satu baris per siswa per hari.
                $existing = $db->table('presensi_siswa')
                    ->where('id_siswa', $siswa->id_siswa)
                    ->where('tgl', $tanggal)
                    ->first();
                if ($existing && static::intVal($existing->id_kelas ?? 0) > 0) {
                    $idKelas = static::intVal($existing->id_kelas);
                }
                if ($idKelas <= 0) {
                    $idKelas = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
                }
                if ($idKelas <= 0) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} tidak terdaftar di kelas aktif.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, 0),
                    ]);
                }

                if (! self::isSiswaAktif(static::intVal($siswa->id_siswa))) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} sudah tidak aktif (lulus/pindah/keluar) sehingga tidak dapat diabsen.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
                    ]);
                }

                if ($mode === 'masuk') {
                    if (($jadwalMsg = $this->isOutsideJadwalMasukSiswa($tanggal, $jam)) !== null) {
                        return $this->response->json(['status' => false, 'type' => 'error', 'message' => $jadwalMsg]);
                    }

                    return $this->processCheckIn($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $metode);
                }
                if (($pulangMsg = $this->isTooEarlyPulangSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $pulangMsg]);
                }

                return $this->processCheckOut($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $metode);
            }

            // Fallback: cek guru/GTK dengan nomor yang sama (nomor_rfid → NIP → kode_guru → username).
            $guru = $this->findGuruByRfid($rfidValue) ?? $this->findGuruByQr($rfidValue);
            if ($guru) {
                $guruMetode = (! empty($guru->nomor_rfid) && strcasecmp(trim(static::strVal($guru->nomor_rfid)), $rfidValue) === 0)
                    ? 'rfid' : 'qr';

                return $this->processGuruScan($guru, $mode, $tanggal, [
                    'lat' => static::floatVal($this->request->input('lat')),
                    'lng' => static::floatVal($this->request->input('lng')),
                    'akurasi' => static::floatVal($this->request->input('accuracy')),
                    'lokasi_id' => null,
                ], $guruMetode);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Nomor kartu tidak terdaftar. Tempel kartu RFID, tembak QR, atau ketik NIS yang sudah didaftarkan admin.',
            ]);
        }

        // ── Fingerprint (GEISA GX330 via HTTP Push) ───────────────────────
        // Mesin sidik jari mengirim UID/UserID sebagai fingerprint_uid
        // (atau user_id). Jika dikirim, gunakan sebagai identifier utama.
        $fpUid = trim(static::strVal($this->request->input('fingerprint_uid') ?? $this->request->input('user_id')));
        $fpUid = preg_split('/\s+/', $fpUid, 2)[0] ?? '';
        $useFp = $fpUid !== '';

        if ($useFp) {
            // Cari siswa berdasarkan fingerprint_uid terlebih dahulu.
            $siswa = $this->findSiswaByFingerprint($fpUid);
            if ($siswa) {
                // Validasi geofence & jam operasional sebelum proses siswa.
                $lat = static::floatVal($this->request->input('lat'));
                $lng = static::floatVal($this->request->input('lng'));
                $accuracy = static::floatVal($this->request->input('accuracy'));
                $geoCheck = $this->checkScanLokasi($lat, $lng, $accuracy);
                if (! $geoCheck['ok']) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $geoCheck['message']]);
                }
                $scanLoc = ['lat' => $geoCheck['lat'], 'lng' => $geoCheck['lng'], 'akurasi' => $geoCheck['accuracy'], 'lokasi_id' => $geoCheck['lokasi_id']];

                if ($liburMsg = $this->isHariLibur($tanggal)) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $liburMsg]);
                }
                if (($winMsg = $this->isOutsideScanWindow($mode)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $winMsg]);
                }

                $idGuru = $this->resolveGuruId();
                $db = DB::connection();
                $jam = $this->jamScan();

                // Lookup satu baris per siswa per hari.
                $existing = $db->table('presensi_siswa')
                    ->where('id_siswa', $siswa->id_siswa)
                    ->where('tgl', $tanggal)
                    ->first();
                if ($existing && static::intVal($existing->id_kelas ?? 0) > 0) {
                    $idKelas = static::intVal($existing->id_kelas);
                }
                if ($idKelas <= 0) {
                    $idKelas = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
                }
                if ($idKelas <= 0) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} tidak terdaftar di kelas aktif.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, 0),
                    ]);
                }

                if (! self::isSiswaAktif(static::intVal($siswa->id_siswa))) {
                    return $this->response->json([
                        'status' => false,
                        'type' => 'error',
                        'message' => "Siswa {$siswa->nama} sudah tidak aktif (lulus/pindah/keluar) sehingga tidak dapat diabsen.",
                        'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
                    ]);
                }

                if ($mode === 'masuk') {
                    if (($jadwalMsg = $this->isOutsideJadwalMasukSiswa($tanggal, $jam)) !== null) {
                        return $this->response->json(['status' => false, 'type' => 'error', 'message' => $jadwalMsg]);
                    }

                    return $this->processCheckIn($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc);
                }
                if (($pulangMsg = $this->isTooEarlyPulangSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $pulangMsg]);
                }

                return $this->processCheckOut($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc);
            }

            // Fallback: cek guru/GTK berdasarkan fingerprint_uid.
            $guru = $this->findGuruByFingerprint($fpUid);
            if ($guru) {
                return $this->processGuruScan($guru, $mode, $tanggal, [
                    'lat' => static::floatVal($this->request->input('lat')),
                    'lng' => static::floatVal($this->request->input('lng')),
                    'akurasi' => static::floatVal($this->request->input('accuracy')),
                    'lokasi_id' => null,
                ]);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Sidik jari tidak terdaftar. Hubungi admin untuk pendaftaran UserID mesin.',
            ]);
        }

        if ($qrValue === '') {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => 'QR Code, NIS, atau kartu RFID kosong.']);
        }
        if (! in_array($mode, ['masuk', 'keluar'], true)) {
            return $this->response->statusCode(400)->json([
                'status' => false, 'type' => 'error',
                'message' => 'Mode tidak valid. Gunakan mode masuk atau keluar.',
            ]);
        }

        // ── GEOFENCE: koordinat perangkat pemindai (kiosk) wajib di area sekolah ──
        $lat = static::floatVal($this->request->input('lat'));
        $lng = static::floatVal($this->request->input('lng'));
        $accuracy = static::floatVal($this->request->input('accuracy'));
        $geoCheck = $this->checkScanLokasi($lat, $lng, $accuracy);
        if (! $geoCheck['ok']) {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => $geoCheck['message']]);
        }
        $scanLat = $geoCheck['lat'];
        $scanLng = $geoCheck['lng'];
        $scanAcc = $geoCheck['accuracy'];
        $lokasiId = $geoCheck['lokasi_id'];

        // Tolak scan pada hari libur (konsisten dengan check-in manual)
        if ($liburMsg = $this->isHariLibur($tanggal)) {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => $liburMsg]);
        }

        // ── JAM OPERASIONAL: scan di luar jendela operasional qr_scan_* ditolak,
        // untuk kedua arah (masuk maupun pulang). Batasan jadwal (masuk & pulang)
        // mengikuti absen wajah dan dicek setelah siswa teridentifikasi (lihat
        // sebelum processCheckIn/CheckOut).
        if (($winMsg = $this->isOutsideScanWindow($mode)) !== null) {
            return $this->response->json(['status' => false, 'type' => 'error', 'message' => $winMsg]);
        }

        $scanLoc = ['lat' => $scanLat, 'lng' => $scanLng, 'akurasi' => $scanAcc, 'lokasi_id' => $lokasiId];

        // Wali kelas tidak boleh mencatat presensi guru/GTK via endpoint siswa.
        $isWaliScanner = ($auth && $auth['reason'] === 'wali_kelas');

        // 1. Cek prefix eksplisit guru (misal GURU:xxx atau GTK:xxx)
        $isExplicitGuru = (stripos($qrValue, 'GURU:') === 0 || stripos($qrValue, 'GTK:') === 0);
        if ($isExplicitGuru) {
            if ($isWaliScanner) {
                try {
                    Log::warning('[PresensiSiswaQr] wali scan guru ditolak ip={ip} qr={qr}', ['ip' => $this->request->ip(), 'qr' => self::maskQrForLog($qrValue)]);
                } catch (\Throwable $e) {
                }

                return $this->response->statusCode(403)->json([
                    'status' => false, 'type' => 'error',
                    'message' => 'Wali kelas hanya dapat mencatat siswa kelas perwaliannya.',
                ]);
            }
            $guru = $this->findGuruByQr($qrValue);
            if ($guru) {
                $guruSource = (! empty($guru->nomor_rfid) && $guru->nomor_rfid === $qrValue) ? 'rfid' : 'qr';

                return $this->processGuruScan($guru, $mode, $tanggal, $scanLoc, $guruSource);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Guru tidak ditemukan. Pastikan QR Card Guru valid.',
            ]);
        }

        // 2. Cek siswa terlebih dahulu
        $siswa = $this->findSiswaByQr($qrValue);
        if (! $siswa) {
            // 3. Fallback: Cek apakah QR ini milik Guru/GTK (NIP, kode_guru, username)
            $guru = $this->findGuruByQr($qrValue);
            if ($guru) {
                if ($isWaliScanner) {
                    try {
                        Log::warning('[PresensiSiswaQr] wali scan guru ditolak ip={ip} qr={qr}', ['ip' => $this->request->ip(), 'qr' => self::maskQrForLog($qrValue)]);
                    } catch (\Throwable $e) {
                    }

                    return $this->response->statusCode(403)->json([
                        'status' => false, 'type' => 'error',
                        'message' => 'Wali kelas hanya dapat mencatat siswa kelas perwaliannya.',
                    ]);
                }
                $guruSource = (! empty($guru->nomor_rfid) && $guru->nomor_rfid === $qrValue) ? 'rfid' : 'qr';

                return $this->processGuruScan($guru, $mode, $tanggal, $scanLoc, $guruSource);
            }

            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => 'Data tidak ditemukan. Pastikan QR Card Siswa atau Guru valid.',
            ]);
        }

        // Hanya siswa AKTIF (buku_induk.status = '1') boleh diabsen.
        // LULUS (2) / PINDAH (3) / KELUAR (4) ditolak di semua jalur scan.
        if (! self::isSiswaAktif(static::intVal($siswa->id_siswa))) {
            return $this->response->json([
                'status' => false,
                'type' => 'error',
                'message' => "Siswa {$siswa->nama} sudah tidak aktif (lulus/pindah/keluar) sehingga tidak dapat diabsen.",
                'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
            ]);
        }

        // Jika id_kelas tidak dikirim, coba ambil dari data kelas siswa
        if ($idKelas <= 0) {
            $idKelas = $this->getKelasAktifSiswa(static::intVal($siswa->id_siswa));
        }
        if ($idKelas <= 0) {
            return $this->response->json([
                'status' => false,
                'message' => "Siswa {$siswa->nama} tidak terdaftar di kelas aktif.",
                'siswa' => $this->formatSiswaInfo($siswa, null, 0),
            ]);
        }

        // Wali kelas hanya boleh scan siswa dari kelas perwaliannya
        if ($auth && $auth['reason'] === 'wali_kelas') {
            $allowedKelas = array_values(array_unique(array_map(static fn ($v): int => static::intVal($v), (array) ($auth['wali_kelas']))));
            if (! in_array($idKelas, $allowedKelas, true)) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'type' => 'error',
                    'message' => "Siswa {$siswa->nama} bukan siswa kelas perwalian Anda. Anda hanya dapat mencatat kelas perwalian.",
                    'siswa' => $this->formatSiswaInfo($siswa, null, $idKelas),
                ]);
            }
        }

        // Resolve id_guru dari sesi (bisa NULL jika diakses publik)
        $idGuru = $this->resolveGuruId();

        $db = DB::connection();
        $jam = $this->jamScan();

        try {
            // Lookup satu baris per siswa per hari (abaikan id_kelas dari client
            // agar manipulasi id_kelas / pindah kelas tidak menciptakan duplikat).
            $existing = $db->table('presensi_siswa')
                ->where('id_siswa', $siswa->id_siswa)
                ->where('tgl', $tanggal)
                ->first();
            if ($existing && static::intVal($existing->id_kelas ?? 0) > 0) {
                // Kunci ke kelas yang sudah tercatat; jangan percaya id_kelas POST.
                $idKelas = static::intVal($existing->id_kelas);
            }

            // Deteksi sumber pemindaian (apakah cocok nomor_rfid atau QR biasa)
            $source = (! empty($siswa->nomor_rfid) && strcasecmp(trim(static::strVal($siswa->nomor_rfid)), $qrValue) === 0) ? 'rfid' : 'qr';

            if ($mode === 'masuk') {
                // Batasan jadwal masuk ala absen wajah (buka 1 jam sebelum
                // jam_masuk, tutup 3 jam setelah jam_masuk hari ini).
                if (($jadwalMsg = $this->isOutsideJadwalMasukSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $jadwalMsg]);
                }

                return $this->processCheckIn($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $source);
            } else {
                // Batasan jadwal pulang: tolak scan keluar sebelum pulang
                // dibuka (jendela masuk ditutup atau jam_pulang tercapai).
                if (($pulangMsg = $this->isTooEarlyPulangSiswa($tanggal, $jam)) !== null) {
                    return $this->response->json(['status' => false, 'type' => 'error', 'message' => $pulangMsg]);
                }

                return $this->processCheckOut($db, $siswa, $existing, $idKelas, $idGuru, $tanggal, $jam, $scanLoc, $source);
            }

        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::scanQr] '.$e->getMessage());

            return $this->response->json(['status' => false, 'type' => 'error', 'message' => 'Terjadi kesalahan sistem. Coba scan ulang.']);
        }
    }

    /**
     * Validasi lokasi perangkat pemindai (kiosk) terhadap titik absensi sekolah.
     * Fail-closed: tanpa koordinat valid di dalam radius → scan ditolak.
     *
     * @return array{ok:bool, message:string, lat:float, lng:float, accuracy:int, lokasi_id:int}
     */
    private function checkScanLokasi(float $lat, float $lng, float $accuracy): array
    {
        $acc = static::intVal($accuracy);

        if (($lat === 0.0 && $lng === 0.0) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return ['ok' => false, 'message' => 'Koordinat GPS tidak valid. Pindah ke area terbuka lalu scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }

        // Sinyal mock: hanya akurasi 0 yang pasti palsu. Nilai 1/5 dan
        // koordinat bulat (.0000) sering muncul dari GPS asli presisi
        // tinggi, jadi jangan ditolak agar tidak false-positive.
        if ($acc === 0) {
            return ['ok' => false, 'message' => 'Terdeteksi lokasi palsu (mock location). Matikan Fake GPS lalu scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }
        if ($acc > 1000) {
            return ['ok' => false, 'message' => 'Akurasi GPS terlalu rendah (±'.$acc.'m). Nyalakan GPS presisi tinggi lalu scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }

        try {
            $db = DB::connection();
            if (! Schema::hasTable('absensi_lokasi')) {
                return ['ok' => false, 'message' => 'Titik lokasi sekolah belum dikonfigurasi admin.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
            }
            $rows = $db->table('absensi_lokasi')->get();
            if ($rows->isEmpty()) {
                return ['ok' => false, 'message' => 'Titik lokasi sekolah belum dikonfigurasi admin.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
            }

            $setting = $this->getSettingRow();
            $defaultRadius = (float) ($setting->radius_meter ?? 100);
            if ($defaultRadius <= 0) {
                $defaultRadius = 100;
            }

            $best = null;
            foreach ($rows as $loc) {
                $radius = (float) (! empty($loc->radius_meter) ? $loc->radius_meter : $defaultRadius);
                if ($radius <= 0) {
                    continue;
                }
                $dist = Geo::distanceMeter($lat, $lng, static::floatVal($loc->lat), static::floatVal($loc->lng));
                if ($dist <= $radius && ($best === null || $dist < $best['jarak'])) {
                    $best = ['lokasi_id' => static::intVal($loc->id), 'jarak' => $dist];
                }
            }

            if ($best === null) {
                return ['ok' => false, 'message' => 'Di luar area sekolah. Scan QR hanya bisa dilakukan di lokasi yang sudah ditentukan.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
            }

            return ['ok' => true, 'message' => '', 'lat' => $lat, 'lng' => $lng, 'accuracy' => $acc, 'lokasi_id' => $best['lokasi_id']];
        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::checkScanLokasi] '.$e->getMessage());

            return ['ok' => false, 'message' => 'Gagal memverifikasi lokasi. Coba scan ulang.', 'lat' => 0.0, 'lng' => 0.0, 'accuracy' => $acc, 'lokasi_id' => 0];
        }
    }

    /**
     * Deteksi error duplikat key lintas driver (MySQL 1062, SQLite, Postgres).
     */
    private static function isDuplicateKeyError(\Throwable $e): bool
    {
        $msg = strtolower($e->getMessage().' '.$e->getCode());

        return str_contains($msg, 'duplicate')
            || str_contains($msg, 'uq_ps')
            || str_contains($msg, 'unique constraint')
            || str_contains($msg, '1062');
    }

    /**
     * Cek jendela jam operasional scanner QR (absensi_setting).
     * Berlaku untuk kedua mode: dulu hanya scan masuk yang dijaga, sehingga
     * scanner yang ditinggal menyala bisa mencatat "pulang" pukul 23:00 atau
     * bahkan 05:00 keesokan harinya.
     *
     * @return string|null pesan penolakan bila di luar jam, null bila boleh
     */
    private function isOutsideScanWindow(string $mode = 'masuk', ?string $jamSekarang = null): ?string
    {
        try {
            $db = DB::connection();
            if (! Schema::hasTable('absensi_setting')) {
                return null;
            }
            $row = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
            if (! $row) {
                return null;
            }
            if (static::intVal($row->qr_scan_aktif ?? 0) !== 1) {
                return null;
            }

            $mulai = substr(static::strVal($row->qr_scan_mulai ?? '05:30:00'), 0, 5);
            $selesai = substr(static::strVal($row->qr_scan_selesai ?? '18:00:00'), 0, 5);
            if ($mulai === '' || $selesai === '' || $mulai >= $selesai) {
                return null;
            }

            // $jamSekarang dipakai getModeTabState supaya status tab dan
            // penolakan scan memakai angka yang sama.
            $now = substr($jamSekarang ?? date('H:i:s'), 0, 5);
            if ($now < $mulai || $now > $selesai) {
                $arah = $mode === 'keluar'
                    ? 'Scan pulang ditutup pukul '.$selesai.'.'
                    : 'Scan masuk dibuka kembali pukul '.$mulai.'.';

                return 'Di luar jam operasional scan ('.$mulai.'–'.$selesai.'). '.$arah;
            }
        } catch (\Throwable $e) {
            // Gagal baca setting → jangan blokir
        }

        return null;
    }

    /**
     * Jadwal efektif siswa pada satu tanggal: absensi_jadwal_kerja (per hari)
     * → absensi_setting. Mendelegasikan ke AttendancePolicy agar ambang telat,
     * jendela scan, poin, dan rekap memakai angka yang sama persis.
     *
     * @return array{jam_masuk: string, jam_pulang: string, grace_menit: int, sumber: string}
     */
    private function getJadwalEfektifSiswa(string $tanggal): array
    {
        return AttendancePolicy::jadwalSiswa($tanggal);
    }

    /**
     * Batasan scan MASUK siswa ala absen wajah guru (Attendance::checkIn):
     * dibuka 1 jam sebelum jam_masuk, ditutup 3 jam setelah jam_masuk.
     *
     * @return string|null pesan penolakan bila di luar jendela, null bila boleh
     */
    private function isOutsideJadwalMasukSiswa(string $tanggal, ?string $jamSekarang = null): ?string
    {
        try {
            $jadwal = $this->getJadwalEfektifSiswa($tanggal);
            $jamMasuk = $jadwal['jam_masuk'];
            $bukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) - 3600);
            $tutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) + (3 * 3600));
            $now = $jamSekarang ?? date('H:i:s');
            // Normalisasi ke H:i:s bila pemanggil mengirim H:i
            if (strlen(static::strVal($now)) === 5) {
                $now .= ':00';
            }
            if ($now < $bukaMasuk) {
                return 'Absen Masuk belum dibuka. Jadwal: '.substr(static::strVal($jamMasuk), 0, 5)
                    .' (Dibuka '.substr(static::strVal($bukaMasuk), 0, 5).')';
            }
            if ($now > $tutupMasuk) {
                return 'Waktu Absen Masuk habis. Batas: '.substr(static::strVal($tutupMasuk), 0, 5);
            }
        } catch (\Throwable $e) {
            // Gagal hitung → jangan blokir
        }

        return null;
    }

    /**
     * Jam buka efektif scan PULANG siswa: langsung dibuka begitu jendela
     * absen masuk ditutup (tutup_masuk), atau saat jam_pulang — mana yang
     * lebih dulu. Normalnya tutup_masuk (mis. 10:15) lebih awal dari
     * jam_pulang (mis. 14:00), sehingga tab/scan pulang aktif sejak
     * jendela masuk ditutup.
     *
     * @return string H:i:s
     */
    private function getBukaPulangEfektifSiswa(string $tanggal): string
    {
        $jadwal = $this->getJadwalEfektifSiswa($tanggal);
        $tutup = date('H:i:s', strtotime(static::strVal($jadwal['jam_masuk'])) + (3 * 3600));
        $plg = $jadwal['jam_pulang'];
        if (strlen(static::strVal($plg)) === 5) {
            $plg .= ':00';
        }

        return min($tutup, $plg);
    }

    /**
     * Batasan scan PULANG/KELUAR siswa: ditolak bila belum sampai jam buka
     * efektif (tutup_masuk terlewati atau jam_pulang tercapai).
     *
     * @return string|null pesan penolakan bila terlalu awal, null bila boleh
     */
    private function isTooEarlyPulangSiswa(string $tanggal, ?string $jamSekarang = null): ?string
    {
        try {
            $buka = $this->getBukaPulangEfektifSiswa($tanggal);
            $now = $jamSekarang ?? date('H:i:s');
            if (strlen(static::strVal($now)) === 5) {
                $now .= ':00';
            }
            if ($now < $buka) {
                return 'Belum waktunya pulang. Pulang dibuka pukul '.substr(static::strVal($buka), 0, 5).'.';
            }
        } catch (\Throwable $e) {
            // Gagal hitung → jangan blokir
        }

        return null;
    }

    /**
     * Status tab mode scanner untuk view (menyesuaikan jadwal hari ini).
     * Masuk terbuka bila: dalam jendela operasional qr_scan_* DAN dalam
     * jendela jadwal [jam_masuk−1jam, jam_masuk+3jam] (ala absen wajah).
     * Pulang terbuka bila: jendela masuk sudah ditutup ATAU jam_pulang
     * tercapai (mana yang lebih dulu) — tab Pulang langsung aktif
     * begitu scan masuk ditutup — dan tertutup lagi oleh jendela
     * operasional qr_scan_* yang sama seperti tab Masuk.
     *
     * @return array{jam_masuk:string,jam_pulang:string,buka_masuk:string,tutup_masuk:string,buka_pulang:string,masuk_open:bool,pulang_open:bool,masuk_msg:string,pulang_msg:string,now:string,default_mode:string,qr_aktif:bool,qr_mulai:string,qr_selesai:string}
     */
    private function getModeTabState(string $tanggal, ?string $nowHms = null): array
    {
        $now = $nowHms ?? date('H:i:s');
        if (strlen(static::strVal($now)) === 5) {
            $now .= ':00';
        }
        $jadwal = $this->getJadwalEfektifSiswa($tanggal);
        $jamMasuk = $jadwal['jam_masuk'];
        $jamPulang = $jadwal['jam_pulang'];
        $bukaMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) - 3600);
        $tutupMasuk = date('H:i:s', strtotime(static::strVal($jamMasuk)) + (3 * 3600));

        $masukOpen = ($now >= $bukaMasuk && $now <= $tutupMasuk);
        $masukMsg = '';
        if ($now < $bukaMasuk) {
            $masukMsg = 'Absen Masuk belum dibuka. Jadwal: '.substr(static::strVal($jamMasuk), 0, 5)
                .' (Dibuka '.substr(static::strVal($bukaMasuk), 0, 5).')';
        } elseif ($now > $tutupMasuk) {
            $masukMsg = 'Waktu Absen Masuk habis. Batas: '.substr(static::strVal($tutupMasuk), 0, 5);
        }
        // Lapisan jendela operasional qr_scan_* (khusus masuk) + datanya
        // untuk hitung ulang di browser (auto-switch tanpa reload).
        $qrAktif = false;
        $qrMulai = '';
        $qrSelesai = '';
        try {
            $db = DB::connection();
            if (Schema::hasTable('absensi_setting')) {
                $row = $db->table('absensi_setting')->orderBy('id', 'asc')->first();
                if ($row && static::intVal($row->qr_scan_aktif ?? 0) === 1) {
                    $qrAktif = true;
                    $qrMulai = substr(static::strVal($row->qr_scan_mulai ?? '05:30:00'), 0, 5);
                    $qrSelesai = substr(static::strVal($row->qr_scan_selesai ?? '18:00:00'), 0, 5);
                    if ($qrMulai === '' || $qrSelesai === '' || $qrMulai >= $qrSelesai) {
                        $qrAktif = false;
                    }
                }
            }
        } catch (\Throwable $e) {
        }
        if ($masukOpen && ($winMsg = $this->isOutsideScanWindow('masuk', $now)) !== null) {
            $masukOpen = false;
            $masukMsg = $winMsg;
        }

        $bukaPulang = $this->getBukaPulangEfektifSiswa($tanggal);
        $pulangOpen = ($now >= $bukaPulang);
        $pulangMsg = $pulangOpen ? '' : 'Belum waktunya pulang. Pulang dibuka pukul '.substr(static::strVal($bukaPulang), 0, 5).'.';
        // Tab pulang dulu hanya punya batas bawah, jadi scanner yang ditinggal
        // menyala tetap membuka tab pulang sampai lewat tengah malam. Jendela
        // operasional yang sama dengan tab masuk sekarang ikut menutupnya.
        if ($pulangOpen && ($winMsgKeluar = $this->isOutsideScanWindow('keluar', $now)) !== null) {
            $pulangOpen = false;
            $pulangMsg = $winMsgKeluar;
        }

        return [
            'jam_masuk' => substr(static::strVal($jamMasuk), 0, 5),
            'jam_pulang' => substr(static::strVal($jamPulang), 0, 5),
            'buka_masuk' => substr(static::strVal($bukaMasuk), 0, 5),
            'tutup_masuk' => substr(static::strVal($tutupMasuk), 0, 5),
            'buka_pulang' => substr(static::strVal($bukaPulang), 0, 5),
            'masuk_open' => $masukOpen,
            'pulang_open' => $pulangOpen,
            'masuk_msg' => $masukMsg,
            'pulang_msg' => $pulangMsg,
            'now' => substr(static::strVal($now), 0, 5),
            'default_mode' => (! $masukOpen && $pulangOpen) ? 'keluar' : 'masuk',
            'qr_aktif' => $qrAktif,
            'qr_mulai' => $qrMulai,
            'qr_selesai' => $qrSelesai,
        ];
    }

    /**
     * Cek hari libur mingguan / nasional. Sumber tunggal: AttendancePolicy.
     *
     * Sebelumnya fungsi ini membaca `setting.hari_libur_mingguan` — kolom yang
     * tidak pernah ada di tabel `setting` — sehingga hasilnya selalu jatuh ke
     * default 'Sun' dan bisa berbeda dari halaman absensi manual.
     *
     * @return string|null keterangan libur, atau null bila hari kerja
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

    // ─────────────────────────────────────────────────────────────────────────
    // AJAX: Riwayat scan hari ini
    // GET: ?tanggal=YYYY-MM-DD (opsional), ?id_kelas=X (opsional), ?limit=50
    // ─────────────────────────────────────────────────────────────────────────

    public function getHistory(): mixed
    {
        // Otorisasi & validasi hash jika dipanggil dari /guru/presensi-siswa atau /presensi-siswa
        $uriStr = request()->path();
        $auth = null;
        if (strpos($uriStr, 'presensi-siswa') !== false) {
            $auth = $this->checkAuthorization();
            if (! $auth['authorized']) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'data' => [],
                    'message' => $auth['message'],
                ]);
            }
            $hash = $this->requestHash();
            if (! self::isValidHash($hash, static::intVal($auth['user']?->id))) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'data' => [],
                    'message' => 'Token keamanan (hash) tidak valid atau telah kedaluwarsa.',
                ]);
            }
        } else {
            // Jalur publik: throttle ringan + token kiosk bila diaktifkan.
            try {
                if ($this->throttleCheck('qrhist_'.md5((string) $this->request->ip()), 120, 60) === false) {
                    return $this->response->statusCode(429)->json(['status' => false, 'data' => [], 'message' => 'Terlalu banyak permintaan. Coba lagi.']);
                }
            } catch (\Throwable $e) {
            }
            // Halaman scanner milik staf yang sedang login memakai endpoint ini
            // untuk feed 25 detik; mereka bebas token kiosk hanya bila lolos
            // checkAuthorization() (admin/kepsek/piket/wali), sama seperti
            // scanQr. $auth terisi agar pembatasan wali kelas di bawah aktif.
            // Guru lain, siswa, dan tamu wajib membawa token kiosk perangkat.
            $stafLogin = false;
            if ($this->isLoggedIn() && ($this->isAdmin() || $this->isGuru())) {
                $auth = $this->checkAuthorization();
                $stafLogin = ! empty($auth['authorized']);
                if (! $stafLogin) {
                    $auth = null;
                }
            }
            if (! $stafLogin) {
                $kioskMsg = $this->checkKioskToken();
                if ($kioskMsg !== null) {
                    return $this->response->statusCode(403)->json(['status' => false, 'data' => [], 'message' => $kioskMsg]);
                }
            }
        }

        $tanggal = trim((string) ($this->request->query('tanggal') ?: date('Y-m-d')));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) || $tanggal > date('Y-m-d')) {
            $tanggal = date('Y-m-d');
        }
        // Riwayat selain hari ini memuat data pribadi siswa — hanya staf
        // yang lolos checkAuthorization() (bukan sekadar sesi login, bukan
        // perangkat kiosk bertoken).
        if ($tanggal !== date('Y-m-d') && empty($auth['authorized'])) {
            return $this->response->statusCode(403)->json(['status' => false, 'data' => [], 'message' => 'Akses ditolak']);
        }
        $idKelas = (int) ($this->request->query('id_kelas') ?? 0);
        $filterRole = trim((string) ($this->request->query('filter_role') ?? ''));
        $limit = (int) ($this->request->query('limit') ?? 50);
        $limit = max(1, min($limit, 200));
        $offset = max(0, (int) ($this->request->query('offset') ?? 0));
        // Ambil satu baris ekstra untuk penanda has_more (pagination "muat lebih banyak")
        $fetch = $offset + $limit + 1;

        // Wali kelas hanya boleh melihat riwayat kelas perwaliannya
        $isWali = $auth && $auth['reason'] === 'wali_kelas';
        $allowedKelas = $isWali ? array_values(array_unique(array_map(static fn ($v): int => static::intVal($v), (array) ($auth['wali_kelas'])))) : [];
        if ($isWali) {
            if ($idKelas > 0 && ! in_array($idKelas, $allowedKelas, true)) {
                return $this->response->statusCode(403)->json([
                    'status' => false,
                    'data' => [],
                    'message' => 'Anda hanya dapat melihat riwayat kelas perwalian Anda.',
                ]);
            }
            if ($idKelas <= 0 && count($allowedKelas) === 1) {
                $idKelas = $allowedKelas[0];
            }
        }

        try {
            $db = DB::connection();
            $rows = [];

            // 1. Ambil data Siswa (kecuali difilter khusus guru)
            if ($filterRole !== 'guru') {
                $builder = $db->table('presensi_siswa as ps')
                    ->select('ps.id', 'ps.id_siswa', 'ps.id_kelas', 'ps.tgl', 'ps.jam_masuk', 'ps.jam_keluar',
                        'ps.status', 'ps.keterangan', 'ps.updated_at',
                        'ms.nama', 'ms.nis', 'ms.nisn', 'ms.foto',
                        'mk.nama_kelas')
                    ->selectRaw("'siswa' as role")
                    ->join('master_siswa as ms', 'ms.id_siswa', '=', 'ps.id_siswa')
                    ->leftJoin('master_kelas as mk', 'mk.id_kelas', '=', 'ps.id_kelas')
                    ->leftJoin('buku_induk as bi', 'bi.id_siswa', '=', 'ps.id_siswa')
                    ->where(function ($q) {
                        $q->where('bi.status', '1')->orWhereNull('bi.id_siswa');
                    })
                    ->where('ps.tgl', $tanggal);

                if ($idKelas > 0) {
                    $builder->where('ps.id_kelas', $idKelas);
                } elseif ($isWali && ! empty($allowedKelas)) {
                    // Wali kelas multi-perwalian tanpa filter: batasi ke kelas perwaliannya
                    $builder->whereIn('ps.id_kelas', $allowedKelas);
                }

                $siswaRows = $builder->orderBy('ps.updated_at', 'desc')->limit($fetch)->get();

                foreach ($siswaRows as $r) {
                    $r->foto = $this->resolveAvatar((object) ['foto' => $r->foto, 'nama' => $r->nama]);
                    $r->role = 'siswa';
                    if (! empty($r->jam_masuk)) {
                        $r->jam_masuk = substr(static::strVal($r->jam_masuk), 0, 5);
                    }
                    if (! empty($r->jam_keluar)) {
                        $r->jam_keluar = substr(static::strVal($r->jam_keluar), 0, 5);
                    }
                    $rows[] = $r;
                }
            }

            // 2. Ambil data Guru dari absensi_harian (bila tidak filter kelas spesifik dan tidak filter siswa saja)
            // Wali kelas tidak melihat data guru — hanya siswa kelas perwaliannya
            if (! $isWali && $idKelas <= 0 && $filterRole !== 'siswa' && Schema::hasTable('absensi_harian') && Schema::hasTable('master_guru')) {
                $gBuilder = $db->table('absensi_harian as ah')
                    ->select('ah.id', 'ah.id_guru', 'ah.user_id', 'ah.tgl', 'ah.jam_masuk', 'ah.jam_pulang as jam_keluar',
                        'ah.status_masuk as status', 'ah.keterangan', 'ah.updated_at',
                        'mg.nama_guru as nama', 'mg.nip as nis', 'mg.kode_guru as nisn', 'mg.foto')
                    ->selectRaw("'GURU / GTK' as nama_kelas, 'guru' as role")
                    ->leftJoin('master_guru as mg', function ($join) {
                        $join->on('mg.id_user', '=', 'ah.user_id')->orOn('mg.id_guru', '=', 'ah.id_guru');
                    })
                    ->where('ah.tgl', $tanggal);

                $guruRows = $gBuilder->orderBy('ah.updated_at', 'desc')->limit($fetch)->get();

                foreach ($guruRows as $gr) {
                    $gr->foto = $this->resolveGuruAvatar((object) ['foto' => $gr->foto, 'nama_guru' => $gr->nama]);
                    $gr->role = 'guru';
                    if (! empty($gr->jam_masuk)) {
                        $gr->jam_masuk = strlen(static::strVal($gr->jam_masuk)) >= 16
                            ? substr(static::strVal($gr->jam_masuk), 11, 5)
                            : substr(static::strVal($gr->jam_masuk), 0, 5);
                    }
                    if (! empty($gr->jam_keluar)) {
                        $gr->jam_keluar = strlen(static::strVal($gr->jam_keluar)) >= 16
                            ? substr(static::strVal($gr->jam_keluar), 11, 5)
                            : substr(static::strVal($gr->jam_keluar), 0, 5);
                    }
                    $rows[] = $gr;
                }
            }

            // Urutkan gabungan dari yang paling baru
            usort($rows, function ($a, $b) {
                return strcmp(static::strVal($b->updated_at ?? ''), static::strVal($a->updated_at ?? ''));
            });
            $hasMore = count($rows) > ($offset + $limit);
            $rows = array_slice($rows, $offset, $limit);

            // Kiosk publik (/scanner tanpa login): samarkan NIS/NISN/NIP agar
            // endpoint hari-ini tak jadi oracle enumerasi identitas.
            if (! $this->isLoggedIn()) {
                foreach ($rows as $r) {
                    if (isset($r->nis)) {
                        $r->nis = '***';
                    }
                    if (isset($r->nisn)) {
                        $r->nisn = '***';
                    }
                }
            }

            // Summary stats (wali kelas multi-perwalian: agregasi per kelas perwalian)
            if ($isWali && $idKelas <= 0 && count($allowedKelas) > 1) {
                $stats = ['total' => 0, 'hadir' => 0, 'masuk' => 0, 'keluar' => 0, 'siswa_hadir' => 0, 'guru_hadir' => 0];
                foreach ($allowedKelas as $kId) {
                    $s = $this->getStatsHariIni($tanggal, $kId);
                    foreach ($stats as $key => $val) {
                        $stats[$key] = $val + static::intVal($s[$key] ?? 0);
                    }
                }
            } else {
                $stats = $this->getStatsHariIni($tanggal, $idKelas ?: null);
            }

            return $this->response->json([
                'status' => true,
                'data' => $rows,
                'stats' => $stats,
                'total' => count($rows),
                'offset' => $offset,
                'has_more' => $hasMore,
            ]);

        } catch (\Throwable $e) {
            Log::error('[PresensiSiswaQr::getHistory] '.$e->getMessage());

            return $this->response->json(['status' => false, 'data' => [], 'message' => 'Gagal mengambil riwayat.']);
        }
    }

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
