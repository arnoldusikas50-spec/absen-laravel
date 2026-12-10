<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Web Push (VAPID, RFC 8291 aes128gcm) tanpa dependensi eksternal.
 *
 * Kunci VAPID adalah pasangan EC P-256: publik disimpan sebagai
 * base64url uncompressed point (65 byte), privat sebagai base64url
 * skalar 32 byte — keduanya ramah .env. Setiap pesan memakai kunci
 * ECDH ephemeral baru + salt acak sesuai RFC 8291 §3.
 */
class WebPushService
{
    /** Pesan error pengiriman terakhir yang ramah. */
    public string $lastError = '';

    /** Status HTTP push service pada pengiriman terakhir (410/404 = langganan mati). */
    public int $lastStatus = 0;

    /**
     * Pasangan kunci VAPID baru.
     *
     * @return array{0: string, 1: string} [kunci publik base64url, kunci privat base64url]
     */
    public static function generateKeyPair(): array
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                $scalar = random_bytes(32);
                $privateKey = self::privateKeyFromScalar($scalar);
                $publicPoint = self::publicPointFromPrivate($privateKey);

                return [self::base64UrlEncode($publicPoint), self::base64UrlEncode($scalar)];
            } catch (\Throwable $e) {
                Log::warning('[WebPush] pasangan kunci tidak valid, coba lagi: '.$e->getMessage());
            }
        }

        throw new RuntimeException('Gagal membuat pasangan kunci VAPID setelah 10 percobaan.');
    }

    /**
     * Enkripsi payload untuk satu langganan (RFC 8291 §3.4 + RFC 8188
     * aes128gcm, satu record). Mengembalikan body lengkap berisi header
     * 86 byte (salt || rs || idlen || as_public) + ciphertext + tag.
     *
     * Parameter salt/skalar server hanya untuk test deterministik
     * (vektor uji RFC 8291 Appendix A).
     */
    public function encryptPayload(string $uaPublicB64u, string $authB64u, string $plain, ?string $salt = null, ?string $asPrivateScalarB64u = null): string
    {
        $uaPublic = self::base64UrlDecode($uaPublicB64u);
        $authSecret = self::base64UrlDecode($authB64u);
        if (strlen($uaPublic) !== 65 || ($uaPublic[0] ?? '') !== "\x04") {
            throw new InvalidArgumentException('Kunci publik langganan tidak valid.');
        }
        if ($authSecret === '') {
            throw new InvalidArgumentException('Auth secret langganan kosong.');
        }
        if (strlen($plain) > 3900) {
            throw new InvalidArgumentException('Payload melebihi batas aman web push (3900 byte).');
        }

        if ($asPrivateScalarB64u !== null) {
            $asScalar = self::base64UrlDecode($asPrivateScalarB64u);
            if (strlen($asScalar) !== 32) {
                throw new InvalidArgumentException('Skalar privat server tidak valid.');
            }
            $asPrivate = self::privateKeyFromScalar($asScalar);
        } else {
            $asPrivate = self::generateEphemeralKey();
        }
        $asPublic = self::publicPointFromPrivate($asPrivate);

        $uaPublicKey = self::publicKeyFromPoint($uaPublic);
        $sharedSecret = openssl_pkey_derive($uaPublicKey, $asPrivate);
        if ($sharedSecret === false || $sharedSecret === '') {
            throw new RuntimeException('ECDH dengan kunci langganan gagal.');
        }

        $salt = $salt ?? random_bytes(16);

        // RFC 8291 §3.3–3.4.
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $keyInfo = 'WebPush: info'."\x00".$uaPublic.$asPublic;
        $ikm = hash_hmac('sha256', $keyInfo."\x01", $prkKey, true);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        // Record terakhir memakai delimiter padding 0x02 (RFC 8188).
        $tag = '';
        $cipher = openssl_encrypt($plain."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new RuntimeException('Enkripsi payload web push gagal.');
        }

        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }

    /**
     * Kirim satu payload JSON ke push service langganan dengan otentikasi
     * VAPID (JWT ES256). Best-effort: kegagalan dicatat, tidak dilempar.
     */
    public function send(string $endpoint, string $uaPublicB64u, string $authB64u, string $payloadJson, int $ttl = 86400): bool
    {
        $this->lastError = '';
        $this->lastStatus = 0;

        $publicKeyB64 = trim(self::configString('webpush.public_key'));
        $privateKeyB64 = trim(self::configString('webpush.private_key'));
        if ($publicKeyB64 === '' || $privateKeyB64 === '') {
            $this->lastError = 'Web push belum dikonfigurasi (WEBPUSH_PUBLIC_KEY/WEBPUSH_PRIVATE_KEY).';

            return false;
        }

        $privateScalar = self::base64UrlDecode($privateKeyB64);
        if (strlen($privateScalar) !== 32) {
            $this->lastError = 'WEBPUSH_PRIVATE_KEY tidak valid. Hasilkan ulang dengan: php artisan webpush:generate-keys';
            Log::error('[WebPush] WEBPUSH_PRIVATE_KEY bukan skalar 32 byte.');

            return false;
        }

        try {
            $privateKey = self::privateKeyFromScalar($privateScalar);
            $encrypted = $this->encryptPayload($uaPublicB64u, $authB64u, $payloadJson);
        } catch (\Throwable $e) {
            $this->lastError = 'Payload web push tidak dapat dienkripsi.';
            Log::error('[WebPush] enkripsi gagal: '.$e->getMessage());

            return false;
        }

        $jwt = $this->vapidJwt($endpoint, $privateKey);
        if ($jwt === '') {
            $this->lastError = 'Tanda tangan VAPID gagal dibuat.';

            return false;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'vapid t='.$jwt.', k='.$publicKeyB64,
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => (string) max(0, $ttl),
                'Urgency' => 'high',
            ])->timeout(10)->withBody($encrypted, 'application/octet-stream')->post($endpoint);
        } catch (\Throwable $e) {
            $this->lastError = 'Tidak bisa menghubungi push service.';
            Log::error('[WebPush] kirim gagal: '.$e->getMessage());

            return false;
        }

        $this->lastStatus = $response->status();
        if ($response->successful()) {
            return true;
        }

        $this->lastError = 'Push service menolak pengiriman (HTTP '.$this->lastStatus.').';
        Log::error('[WebPush] push ditolak HTTP '.$this->lastStatus.' untuk endpoint '.$this->maskEndpoint($endpoint));

        return false;
    }

    /** Buat JWT VAPID (ES256) untuk endpoint/audience tertentu. */
    private function vapidJwt(string $endpoint, \OpenSSLAsymmetricKey $privateKey): string
    {
        $parts = parse_url($endpoint);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            $this->lastError = 'Endpoint push service tidak valid.';

            return '';
        }
        $audience = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        $subject = self::configString('webpush.subject');
        if ($subject === '') {
            $appUrl = self::configString('app.url');
            $host = parse_url($appUrl, PHP_URL_HOST);
            $subject = 'mailto:admin@'.(is_string($host) && $host !== '' ? $host : 'localhost');
        }

        $header = self::base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::base64UrlEncode((string) json_encode([
            'aud' => $audience,
            'exp' => time() + 43200,
            'sub' => $subject,
        ]));
        $input = $header.'.'.$claims;

        $der = '';
        if (! openssl_sign($input, $der, $privateKey, OPENSSL_ALGO_SHA256)) {
            return '';
        }

        return $input.'.'.self::base64UrlEncode(self::ecdsaDerToRaw($der));
    }

    private static function configString(string $key): string
    {
        $value = config($key);

        return is_string($value) ? $value : '';
    }

    private function maskEndpoint(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        $host = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '?';

        return 'https://'.$host.'/…';
    }

    private static function generateEphemeralKey(): \OpenSSLAsymmetricKey
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                return self::privateKeyFromScalar(random_bytes(32));
            } catch (\Throwable $e) {
                continue;
            }
        }

        throw new RuntimeException('Gagal membuat kunci ephemeral ECDH.');
    }

    /**
     * Bangun kunci privat EC dari skalar 32 byte lewat DER SEC1
     * (komponen publik opsional dibiarkan kosong; OpenSSL menurunkannya).
     */
    private static function privateKeyFromScalar(string $scalar): \OpenSSLAsymmetricKey
    {
        if (strlen($scalar) !== 32) {
            throw new InvalidArgumentException('Skalar kunci privat harus tepat 32 byte.');
        }

        $oid = "\x06\x08\x2A\x86\x48\xCE\x3D\x03\x01\x07"; // prime256v1
        $content = "\x02\x01\x01".self::derLengthPrefixed("\x04", $scalar)."\xA0\x0A".$oid;
        $der = "\x30".self::derLength(strlen($content)).$content;

        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new RuntimeException('Kunci privat EC tidak dapat dimuat OpenSSL.');
        }

        return $key;
    }

    /** Bangun kunci publik EC dari uncompressed point 65 byte via DER SPKI. */
    private static function publicKeyFromPoint(string $point): \OpenSSLAsymmetricKey
    {
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $der = ($prefix === false ? '' : $prefix).$point;

        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new RuntimeException('Kunci publik langganan tidak dapat dimuat OpenSSL.');
        }

        return $key;
    }

    private static function publicPointFromPrivate(\OpenSSLAsymmetricKey $privateKey): string
    {
        $details = openssl_pkey_get_details($privateKey);
        $ec = is_array($details) ? ($details['ec'] ?? null) : null;
        if (! is_array($ec)) {
            throw new RuntimeException('Detail kunci EC tidak tersedia.');
        }

        $x = self::ecCoordinate($ec['x'] ?? null);
        $y = self::ecCoordinate($ec['y'] ?? null);
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException('Koordinat kunci publik EC tidak valid.');
        }

        return "\x04".$x.$y;
    }

    private static function ecCoordinate(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }
        if (strlen($value) === 32) {
            return $value;
        }
        $decoded = base64_decode($value, true);

        return is_string($decoded) && strlen($decoded) === 32 ? $decoded : '';
    }

    /** Konversi signature ECDSA DER menjadi bentuk mentah JOSE (r||s, masing-masing 32 byte). */
    private static function ecdsaDerToRaw(string $der): string
    {
        $pos = 0;
        $readLength = static function () use ($der, &$pos): int {
            $first = ord($der[$pos] ?? "\x00");
            $pos++;
            if ($first < 0x80) {
                return $first;
            }
            $count = $first & 0x7F;
            $length = 0;
            for ($i = 0; $i < $count; $i++) {
                $length = ($length << 8) | ord($der[$pos] ?? "\x00");
                $pos++;
            }

            return $length;
        };

        if (($der[$pos] ?? '') !== "\x30") {
            return '';
        }
        $pos++;
        $readLength();

        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if (($der[$pos] ?? '') !== "\x02") {
                return '';
            }
            $pos++;
            $len = $readLength();
            $value = substr($der, $pos, $len);
            $pos += $len;
            if (strlen($value) > 32) {
                $value = substr($value, -32);
            }
            $parts[] = str_pad($value, 32, "\x00", STR_PAD_LEFT);
        }

        return $parts[0].$parts[1];
    }

    private static function derLengthPrefixed(string $tag, string $content): string
    {
        return $tag.self::derLength(strlen($content)).$content;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = '';
        $remaining = $length;
        while ($remaining > 0) {
            $bytes = chr($remaining & 0xFF).$bytes;
            $remaining >>= 8;
        }

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $b64u): string
    {
        $b64 = strtr(trim($b64u), '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($b64, true);

        return $decoded === false ? '' : $decoded;
    }
}
