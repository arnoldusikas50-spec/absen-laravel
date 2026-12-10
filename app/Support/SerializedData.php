<?php

namespace App\Support;

/**
 * Dekode nilai tersimpan (PHP serialize / JSON) dari kolom database.
 * Dipindah dari BaseController::maybe_unserialize() dan helper global
 * maybe_unserialize() — urutan JSON dulu lalu unserialize, objek PHP tidak
 * pernah dihidrasi (allowed_classes=false).
 */
class SerializedData
{
    public static function decode(mixed $data): mixed
    {
        if (empty($data)) {
            return [];
        }

        if (is_array($data) || is_object($data)) {
            return $data;
        }

        if (! is_string($data)) {
            return $data;
        }

        $decoded = json_decode($data);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        $unserialized = @unserialize($data, ['allowed_classes' => false]);
        if ($unserialized !== false || $data === 'b:0;') {
            return $unserialized;
        }

        return $data;
    }
}
