<?php

namespace App\Http\Controllers\Guru\Concerns;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Helper hash URL, token kiosk, cookie gate, dan URL kiosk.
 */
trait HandlesKioskSession
{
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
}
