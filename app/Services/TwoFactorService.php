<?php

namespace App\Services;

/**
 * TOTP dua faktor (RFC 6238, SHA1/6 digit/30 detik) tanpa dependensi baru.
 *
 * Secret disimpan pengguna pada kolom users.two_factor_secret dengan cast
 * model 'encrypted' — service ini hanya bekerja dengan secret asli
 * (base32) di memori. Kode pemulihan adalah string acak sekali pakai yang
 * hanya hash SHA-256-nya yang disimpan.
 */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Secret baru: 20 byte acak yang di-encode base32 (32 karakter). */
    public function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** URI otpauth:// yang dipindai aplikasi authenticator (Google/Microsoft Authenticator, dll). */
    public function otpAuthUri(string $secret, string $account, string $issuer = 'Absen Sekolah'): string
    {
        return 'otpauth://totp/'
            .rawurlencode($issuer).':'.rawurlencode($account)
            .'?secret='.$secret
            .'&issuer='.rawurlencode($issuer)
            .'&algorithm=SHA1&digits=6&period=30';
    }

    /** Kode 6 digit untuk timestamp tertentu (default sekarang). */
    public function currentCode(string $secret, ?int $timestamp = null): string
    {
        return $this->codeForCounter($secret, intdiv($timestamp ?? time(), 30));
    }

    /**
     * Verifikasi kode dengan toleransi ±$window langkah (default ±1 =
     * ±30 detik) untuk jam perangkat yang meleset.
     */
    public function verify(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $counter = intdiv(time(), 30);
        for ($i = -$window; $i <= $window; $i++) {
            if ($counter + $i < 0) {
                continue;
            }
            if (hash_equals($this->codeForCounter($secret, $counter + $i), $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delapan kode pemulihan sekali pakai format XXXXX-XXXXX.
     * Yang disimpan di DB hanya hash-nya (hashRecoveryCode).
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
        }

        return $codes;
    }

    /** Normalisasi input kode pemulihan: huruf besar, tanpa pemisah. */
    public function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    public function hashRecoveryCode(string $code): string
    {
        return hash('sha256', $this->normalizeRecoveryCode($code));
    }

    private function codeForCounter(string $secret, int $counter): string
    {
        $key = self::base32Decode($secret);
        if ($key === '' || $counter < 0) {
            return '';
        }

        // Counter 8 byte big-endian (RFC 4226), aman untuk nilai >32 bit.
        $bin = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
        $hash = hash_hmac('sha1', $bin, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private static function base32Encode(string $data): string
    {
        $result = '';
        $buffer = 0;
        $bits = 0;
        $length = strlen($data);
        for ($i = 0; $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($data[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $result .= self::ALPHABET[($buffer >> $bits) & 0x1F];
            }
        }
        if ($bits > 0) {
            $result .= self::ALPHABET[($buffer << (5 - $bits)) & 0x1F];
        }

        return $result;
    }

    private static function base32Decode(string $b32): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32) ?? '');
        if ($clean === '') {
            return '';
        }

        $result = '';
        $buffer = 0;
        $bits = 0;
        $length = strlen($clean);
        for ($i = 0; $i < $length; $i++) {
            $value = strpos(self::ALPHABET, $clean[$i]);
            if ($value === false) {
                return '';
            }
            $buffer = ($buffer << 5) | $value;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $result .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        return $result;
    }
}
