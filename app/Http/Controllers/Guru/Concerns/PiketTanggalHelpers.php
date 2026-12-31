<?php

namespace App\Http\Controllers\Guru\Concerns;

/**
 * Helper tanggal untuk validasi edit historis H-7.
 * Digunakan oleh PiketTamuHelpers dan PiketKejadianHelpers.
 */
trait PiketTanggalHelpers
{
    private function terlaluLama(object $row): bool
    {
        $tanggal = trim(static::strVal($row->tanggal ?? ''));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return false;
        }

        return ! $this->bolehEditTanggal($tanggal);
    }
}
