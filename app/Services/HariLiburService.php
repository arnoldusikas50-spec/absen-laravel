<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Satu sumber logika hari libur (absensi_hari_libur).
 *
 * Sebelumnya implementasi save/delete/sync terduplikasi di
 * Admin\LiburController (jalur presensi) dan Admin\KalenderController
 * (jalur kalender) dengan ketelitian berbeda-beda:
 * - save/delete memakai versi Kalender (validasi tanggal, konflik,
 *   rentang maks 366 hari, transaksi, cek keberadaan data);
 * - sync memakai versi Libur (validasi tahun ketat termasuk menolak
 *   year=0, payload API divalidasi ketat per entri, rollback bila tak
 *   ada yang tersimpan) ditambah normalisasi format tanggal Kalender.
 */
class HariLiburService
{
    /**
     * @param  array<string, mixed>  $input  id, is_range, keterangan, tanggal, tanggal_mulai, tanggal_selesai
     * @return array{status: bool, message: string}
     */
    public function save(array $input): array
    {
        $db = DB::connection();
        $id = is_numeric($input['id'] ?? null) ? (int) $input['id'] : 0;
        $isRange = ($input['is_range'] ?? null) === '1' || ($input['is_range'] ?? null) === 1;
        $keterangan = trim(is_scalar($input['keterangan'] ?? null) ? (string) $input['keterangan'] : '');

        if ($keterangan === '') {
            return ['status' => false, 'message' => 'Keterangan hari libur wajib diisi'];
        }
        $keterangan = mb_substr($keterangan, 0, 255);

        // Mode EDIT
        if ($id > 0) {
            $existing = $db->table('absensi_hari_libur')->where('id', $id)->first();
            if (! $existing) {
                return ['status' => false, 'message' => 'Data tidak ditemukan'];
            }

            $tanggal = trim(is_scalar($input['tanggal'] ?? null) ? (string) $input['tanggal'] : '');
            if (! $this->validDate($tanggal)) {
                return ['status' => false, 'message' => 'Format tanggal tidak valid'];
            }

            $conflict = $db->table('absensi_hari_libur')
                ->where('tanggal', $tanggal)
                ->where('id', '!=', $id)
                ->count();
            if ($conflict > 0) {
                return ['status' => false, 'message' => 'Tanggal '.date('d/m/Y', (strtotime($tanggal) ?: time())).' sudah terdaftar sebagai hari libur lain'];
            }

            $db->table('absensi_hari_libur')->where('id', $id)->update([
                'tanggal' => $tanggal,
                'keterangan' => $keterangan,
            ]);

            return ['status' => true, 'message' => 'Data hari libur berhasil diperbarui'];
        }

        // Mode TAMBAH RENTANG
        if ($isRange) {
            $tglMulai = trim(is_scalar($input['tanggal_mulai'] ?? null) ? (string) $input['tanggal_mulai'] : '');
            $tglSelesai = trim(is_scalar($input['tanggal_selesai'] ?? null) ? (string) $input['tanggal_selesai'] : '');

            if (! $this->validDate($tglMulai) || ! $this->validDate($tglSelesai)) {
                return ['status' => false, 'message' => 'Tanggal mulai dan tanggal selesai harus diisi dengan format yang benar'];
            }
            if ($tglMulai > $tglSelesai) {
                return ['status' => false, 'message' => 'Tanggal mulai tidak boleh lebih besar dari tanggal selesai'];
            }

            $diffDays = (int) round((strtotime($tglSelesai) - strtotime($tglMulai)) / 86400) + 1;
            if ($diffDays > 366) {
                return ['status' => false, 'message' => 'Rentang tanggal tidak boleh lebih dari 366 hari sekaligus'];
            }

            $existingMap = [];
            foreach ($db->table('absensi_hari_libur')->where('tanggal', '>=', $tglMulai)->where('tanggal', '<=', $tglSelesai)->get() as $row) {
                $existingMap[$row->tanggal] = $row;
            }

            $inserted = 0;
            $updated = 0;
            $current = (strtotime($tglMulai) ?: time());
            $endTs = strtotime($tglSelesai);

            DB::beginTransaction();
            try {
                while ($current <= $endTs) {
                    $curDate = date('Y-m-d', $current);
                    if (isset($existingMap[$curDate])) {
                        if ($existingMap[$curDate]->keterangan !== $keterangan) {
                            $db->table('absensi_hari_libur')->where('id', $existingMap[$curDate]->id)->update(['keterangan' => $keterangan]);
                            $updated++;
                        }
                    } else {
                        $db->table('absensi_hari_libur')->insert(['tanggal' => $curDate, 'keterangan' => $keterangan]);
                        $inserted++;
                    }
                    $current = (strtotime('+1 day', $current) ?: time());
                }
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('[HariLiburService] save range: '.$e->getMessage());

                return ['status' => false, 'message' => 'Gagal menyimpan rentang libur. Silakan coba lagi.'];
            }

            $msg = 'Rentang '.date('d/m/Y', (strtotime($tglMulai) ?: time())).' – '.date('d/m/Y', (strtotime($tglSelesai) ?: time()))." diproses: {$inserted} hari baru";
            if ($updated > 0) {
                $msg .= ", {$updated} keterangan diperbarui";
            }

            return ['status' => true, 'message' => $msg];
        }

        // Mode TAMBAH SATU TANGGAL
        $tanggal = trim(is_scalar($input['tanggal'] ?? null) ? (string) $input['tanggal'] : '');
        if (! $this->validDate($tanggal)) {
            return ['status' => false, 'message' => 'Format tanggal tidak valid'];
        }

        $row = $db->table('absensi_hari_libur')->where('tanggal', $tanggal)->first();
        if ($row) {
            $db->table('absensi_hari_libur')->where('id', $row->id)->update(['keterangan' => $keterangan]);

            return ['status' => true, 'message' => 'Hari libur '.date('d/m/Y', (strtotime($tanggal) ?: time())).' berhasil diperbarui'];
        }

        $db->table('absensi_hari_libur')->insert(['tanggal' => $tanggal, 'keterangan' => $keterangan]);

        return ['status' => true, 'message' => 'Hari libur '.date('d/m/Y', (strtotime($tanggal) ?: time())).' berhasil disimpan'];
    }

    /**
     * @return array{status: bool, message: string}
     */
    public function delete(int $id): array
    {
        $db = DB::connection();

        if ($id <= 0) {
            return ['status' => false, 'message' => 'ID tidak valid'];
        }

        $row = $db->table('absensi_hari_libur')->where('id', $id)->first();
        if (! $row) {
            return ['status' => false, 'message' => 'Data tidak ditemukan'];
        }

        $db->table('absensi_hari_libur')->where('id', $id)->delete();

        return ['status' => true, 'message' => 'Hari libur '.date('d/m/Y', strtotime($row->tanggal)).' berhasil dihapus'];
    }

    /**
     * @return array{status: bool, message: string, added: int, updated: int, skipped: int}
     */
    public function sync(string $yearInput = ''): array
    {
        $failed = fn (string $message, int $skipped = 0): array => [
            'status' => false, 'message' => $message, 'added' => 0, 'updated' => 0, 'skipped' => $skipped,
        ];

        // '' berarti tahun berjalan; '0' dan nilai lain harus tervalidasi
        // eksplisit agar tidak diam-diam jatuh ke tahun ini.
        $yearInput = trim($yearInput);
        $year = $yearInput === '' ? (int) date('Y') : (int) $yearInput;
        $tahunMin = (int) date('Y') - 1;
        $tahunMaks = (int) date('Y') + 5;
        if ($year < $tahunMin || $year > $tahunMaks) {
            return $failed('Tahun tidak valid. Pilih antara '.$tahunMin.' dan '.$tahunMaks.'.');
        }

        $json = null;
        $apis = [
            "https://dayoffapi.vercel.app/api?year={$year}",
            "https://api-harilibur.vercel.app/api?year={$year}",
        ];

        foreach ($apis as $apiUrl) {
            try {
                $response = Http::timeout(10)->get($apiUrl);
                if ($response->status() === 200) {
                    $data = json_decode($response->body());
                    if (is_array($data) && count($data) > 0) {
                        $json = $data;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("[HariLiburService] gagal fetch {$apiUrl}: ".$e->getMessage());
            }
        }

        if (empty($json)) {
            return $failed("Gagal mengambil data hari libur nasional untuk tahun {$year}. Pastikan koneksi internet server aktif.");
        }

        $db = DB::connection();
        $addedCount = 0;
        $updatedCount = 0;
        $dilewati = 0;
        $diproses = [];

        try {
            DB::beginTransaction();

            foreach ($json as $holiday) {
                if (! is_object($holiday) && ! is_array($holiday)) {
                    $dilewati++;

                    continue;
                }
                $item = (array) $holiday;

                $tanggal = $this->normalisasiTanggalApi($item['tanggal'] ?? $item['holiday_date'] ?? null);
                $keterangan = trim((string) ($item['keterangan'] ?? $item['holiday_name'] ?? ''));
                $isCuti = ! empty($item['is_cuti']);

                if ($tanggal === null || $keterangan === '' || (int) substr($tanggal, 0, 4) !== $year) {
                    $dilewati++;

                    continue;
                }
                if (isset($diproses[$tanggal])) {
                    $dilewati++;

                    continue;
                }
                $diproses[$tanggal] = true;

                // Payload API pihak ketiga bukan sumber terpercaya.
                $keterangan = trim((string) preg_replace('/\s+/u', ' ', $keterangan));
                $label = $keterangan.($isCuti && stripos($keterangan, 'cuti') === false ? ' (Cuti Bersama)' : '');
                $label = mb_substr($label, 0, 255);

                $existing = $db->table('absensi_hari_libur')->where('tanggal', $tanggal)->first();

                if ($existing) {
                    if ($existing->keterangan === $label) {
                        continue;
                    }
                    $db->table('absensi_hari_libur')->where('id', $existing->id)->update(['keterangan' => $label]);
                    $updatedCount++;
                } else {
                    $tertulis = $db->table('absensi_hari_libur')->insert(['tanggal' => $tanggal, 'keterangan' => $label]);
                    if ($tertulis === false) {
                        $dilewati++;
                        Log::error('[HariLiburService] simpan '.$tanggal.' gagal.');

                        continue;
                    }
                    $addedCount++;
                }
            }

            if ($addedCount + $updatedCount === 0) {
                DB::rollBack();

                return $failed("Tidak ada hari libur tahun {$year} yang bisa disimpan dari sumber. {$dilewati} entri dilewati.", $dilewati);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[HariLiburService] sync '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());

            return $failed('Terjadi kesalahan saat menyimpan data hari libur. Detail ada di log aplikasi.');
        }

        $msg = "Sinkronisasi libur nasional tahun {$year} selesai. Ditambahkan: {$addedCount}, Diperbarui: {$updatedCount}.";
        if ($dilewati > 0) {
            $msg .= " {$dilewati} entri dilewati karena formatnya tidak dikenali.";
        }

        return ['status' => true, 'message' => $msg, 'added' => $addedCount, 'updated' => $updatedCount, 'skipped' => $dilewati];
    }

    private function validDate(?string $date): bool
    {
        if (! $date || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));

        return checkdate($m, $d, $y);
    }

    private function normalisasiTanggalApi(mixed $value): ?string
    {
        $value = trim(is_scalar($value) ? (string) $value : '');
        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'] as $format) {
            $dt = \DateTime::createFromFormat('!'.$format, substr($value, 0, 10));
            if ($dt instanceof \DateTime) {
                $hasil = $dt->format('Y-m-d');
                if ($this->validDate($hasil)) {
                    return $hasil;
                }
            }
        }

        $ts = strtotime($value);
        if ($ts === false) {
            return null;
        }
        $hasil = date('Y-m-d', $ts);

        return $this->validDate($hasil) ? $hasil : null;
    }
}
