<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Enkripsi berkas backup secara streaming (AES-256-GCM per chunk 1 MiB)
 * agar dump besar tidak pernah dimuat utuh ke memori.
 *
 * Format: magic "ABENC1", lalu per chunk:
 *   [uint32 BE panjang ciphertext][IV 12 byte][tag 16 byte][ciphertext]
 * Kunci = SHA-256(passphrase) mentah 32 byte.
 */
class BackupEncryptionService
{
    private const MAGIC = 'ABENC1';

    private const CHUNK = 1048576;

    public function __construct(private readonly string $passphrase) {}

    public static function fromConfig(): ?self
    {
        $key = config('backup.encryption_key');

        return is_string($key) && trim($key) !== '' ? new self($key) : null;
    }

    public function encryptFile(string $source, string $destination): bool
    {
        $key = hash('sha256', $this->passphrase, true);
        $in = @fopen($source, 'rb');
        $out = @fopen($destination, 'wb');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }

            return false;
        }

        $ok = fwrite($out, self::MAGIC) !== false;
        while ($ok && ! feof($in)) {
            $chunk = fread($in, self::CHUNK);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            if ($chunk === '') {
                break;
            }
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($cipher === false) {
                $ok = false;
                break;
            }
            $ok = fwrite($out, pack('N', strlen($cipher)).$iv.$tag.$cipher) !== false;
        }

        fclose($in);
        fclose($out);

        if (! $ok) {
            @unlink($destination);
            Log::error('[BackupEncryption] enkripsi gagal untuk '.$source);
        }

        return $ok;
    }

    public function decryptFile(string $source, string $destination): bool
    {
        $key = hash('sha256', $this->passphrase, true);
        $in = @fopen($source, 'rb');
        if ($in === false) {
            return false;
        }

        if ($this->readExact($in, strlen(self::MAGIC)) !== self::MAGIC) {
            fclose($in);

            return false;
        }

        $out = @fopen($destination, 'wb');
        if ($out === false) {
            fclose($in);

            return false;
        }

        $ok = true;
        while (! feof($in)) {
            $lengthRaw = $this->readExact($in, 4);
            if ($lengthRaw === null) {
                break; // EOF bersih di batas chunk
            }
            $unpacked = unpack('N', $lengthRaw);
            if ($unpacked === false) {
                $ok = false;
                break;
            }
            $length = $unpacked[1];
            $iv = $this->readExact($in, 12);
            $tag = $this->readExact($in, 16);
            $cipher = $length > 0 ? $this->readExact($in, $length) : '';
            if ($iv === null || $tag === null || $cipher === null) {
                $ok = false;
                break;
            }
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($plain === false || fwrite($out, $plain) === false) {
                $ok = false;
                break;
            }
        }

        fclose($in);
        fclose($out);

        if (! $ok) {
            @unlink($destination);
            Log::error('[BackupEncryption] dekripsi gagal untuk '.$source);
        }

        return $ok;
    }

    /**
     * Baca tepat $n byte; null bila EOF sebelum lengkap (atau I/O gagal).
     *
     * @param  resource  $fh
     */
    private function readExact($fh, int $n): ?string
    {
        $data = '';
        while (strlen($data) < $n && ! feof($fh)) {
            $remaining = $n - strlen($data);
            if ($remaining < 1) {
                break;
            }
            $chunk = fread($fh, $remaining);
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        return strlen($data) === $n ? $data : null;
    }
}
