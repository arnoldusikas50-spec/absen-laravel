<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Enkripsi descriptor wajah (biometrik) saat disimpan di
 * users.face_descriptor dan face_registration_requests.face_descriptor.
 *
 * Nilai lama yang masih plaintext tetap terbaca lewat fallback decrypt():
 * Crypt::decryptString() gagal → kembalikan apa adanya. Jalankan
 * `php artisan face:encrypt-descriptors` untuk mengenkripsi ulang data lama.
 */
class FaceDescriptorService
{
    /**
     * Enkripsi descriptor JSON sebelum disimpan ke database.
     */
    public static function encrypt(string $descriptor): string
    {
        return Crypt::encryptString($descriptor);
    }

    /**
     * Dekripsi nilai tersimpan. Null/kosong → null; ciphertext valid →
     * plaintext; ciphertext tak valid (data lama plaintext) → nilai asli.
     */
    public static function decrypt(?string $stored): ?string
    {
        if ($stored === null || trim($stored) === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return $stored;
        }
    }

    /**
     * Dekripsi lalu decode JSON descriptor (array 128 float) atau null
     * bila kosong/rusak.
     *
     * @return array<int, float>|null
     */
    public static function descriptor(?string $stored): ?array
    {
        $plain = self::decrypt($stored);
        if ($plain === null) {
            return null;
        }

        $arr = json_decode($plain, true);

        if (! is_array($arr)) {
            return null;
        }

        return array_map(static fn ($v): float => is_numeric($v) ? (float) $v : 0.0, array_values($arr));
    }

    /**
     * Apakah user sudah punya descriptor terdaftar (ciphertext lama
     * plaintext juga terhitung).
     */
    public static function isRegistered(?string $stored): bool
    {
        return self::decrypt($stored) !== null;
    }
}
