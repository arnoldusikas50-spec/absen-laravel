<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DatasiswaCrudHelpers;
use App\Http\Controllers\Concerns\DatasiswaImportHelpers;
use App\Http\Controllers\Concerns\DatasiswaMediaHelpers;
use App\Models\DashboardModel;
use App\Models\DropdownModel;
use App\Models\KelasModel;
use App\Models\LogModel;
use App\Models\MasterModel;

/**
 * Comprehensive student management
 */
class DatasiswaController extends BaseController
{
    use DatasiswaCrudHelpers;
    use DatasiswaImportHelpers;
    use DatasiswaMediaHelpers;

    /**
     * Format tanggal yang diterima untuk "Tanggal Diterima".
     *
     * Disimpan penuh Y-m-d supaya hari dan bulan penerimaan tidak hilang —
     * berguna untuk PPDB dan rekap. Input "2026" (tahun saja, dari form lama
     * atau impor Excel) tetap diterima dan dikembalikan sebagai tanggal 1
     * Januari, jadi data yang sudah terlanjur tersimpan tidak berubah
     * bentuknya.
     */
    public const TANGGAL_MASUK_FORMAT = 'Y-m-d';

    /**
     * Normalisasi tanggal diterima dari input form.
     *
     * Nilai yang tidak bisa dibaca sebagai tanggal dikembalikan null, bukan
     * string mentah — supaya tanggal ngawur tidak tersimpan diam-diam dan
     * muncul lagi sebagai teks aneh di halaman Detail.
     */
    public static function normalisasiTanggalTerima(string $raw): ?string
    {
        $raw = trim(static::strVal($raw));
        if ($raw === '') {
            return null;
        }

        // Tanggal lengkap. Digit satu/tiga bulan atau hari ikut diterima:
        // admin yang mengetik manual sering menulis "2026-1-5", dan akibatnya
        // form menolak siswa yang datanya sebenarnya sah.
        if (preg_match('/^(\d{1,4})-(\d{1,2})-(\d{1,2})$/', $raw, $m) === 1) {
            [$y, $mo, $d] = [static::intVal($m[1]), static::intVal($m[2]), static::intVal($m[3])];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }

            return null;
        }

        // Tahun saja -> 1 Januari.
        if (preg_match('/^\d{4}$/', $raw) === 1) {
            $y = static::intVal($raw);
            if ($y >= 1900 && $y <= 2100) {
                return sprintf('%04d-01-01', $y);
            }

            return null;
        }

        // Slash sebagai pemisah — sering diketik manual.
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $m) === 1) {
            [$d, $mo, $y] = [static::intVal($m[1]), static::intVal($m[2]), static::intVal($m[3])];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }

        return null;
    }

    /**
     * Susun pesan validasi yang menyebut field yang sebenarnya salah.
     *
     * Sebelumnya semua kegagalan dikembalikan dengan teks "Data Sudah ada,
     * Pastikan NIS, NISN dan Username belum digunakan siswa lain" — termasuk
     * saat penyebabnya tanggal diterima atau nama yang salah format. Admin
     * lalu mengejar duplikat yang tidak ada.
     *
     * @param  array<string,string>  $errors
     */
    private function pesanValidasiSiswa(array $errors): string
    {
        if ($errors === []) {
            return 'Data tidak valid.';
        }

        // Pesan validator bisa memakai "already been taken" atau "unique".
        // Keduanya ditangani agar teksnya tetap ramah pengguna.
        foreach (['nis' => 'NIS', 'nisn' => 'NISN', 'username' => 'Username'] as $field => $label) {
            $msg = strtolower(static::strVal($errors[$field] ?? ''));
            if (str_contains($msg, 'unique') || str_contains($msg, 'already been taken')) {
                return "{$label} sudah dipakai siswa lain.";
            }
        }

        $pesan = ['Periksa kembali isian berikut:'];
        foreach ($errors as $field => $err) {
            $pesan[] = ucfirst(str_replace('_', ' ', static::strVal($field))).': '.$err;
        }

        return implode('<br>', $pesan);
    }

    protected MasterModel $masterModel;

    protected DashboardModel $dashboardModel;

    protected DropdownModel $dropdownModel;

    protected LogModel $logModel;

    protected KelasModel $kelasModel;

    public function __construct()
    {
        parent::__construct();
        $this->masterModel = new MasterModel;
        $this->dashboardModel = new DashboardModel;
        $this->dropdownModel = new DropdownModel;
        $this->logModel = new LogModel;
        $this->kelasModel = new KelasModel;
    }

    /**
     * Kolom master_siswa yang boleh diubah massal + panjang maks (anti mass-assignment).
     */
    private const UPDATEABLE_SISWA_FIELDS = [
        'nama' => 100, 'nis' => 20, 'nisn' => 20, 'jenis_kelamin' => 2,
        'tempat_lahir' => 50, 'tanggal_lahir' => 10, 'agama' => 30,
        'status_keluarga' => 30, 'anak_ke' => 5, 'alamat' => 255,
        'rt' => 5, 'rw' => 5, 'kelurahan' => 50, 'kecamatan' => 50,
        'kabupaten' => 50, 'provinsi' => 50, 'kode_pos' => 10, 'hp' => 20,
        'nama_ayah' => 100, 'nohp_ayah' => 20, 'pendidikan_ayah' => 50,
        'pekerjaan_ayah' => 50, 'alamat_ayah' => 255,
        'nama_ibu' => 100, 'nohp_ibu' => 20, 'pendidikan_ibu' => 50,
        'pekerjaan_ibu' => 50, 'alamat_ibu' => 255,
        'nama_wali' => 100, 'nohp_wali' => 20, 'pendidikan_wali' => 50,
        'pekerjaan_wali' => 50, 'alamat_wali' => 255,
        'tahun_masuk' => 10, 'kelas_awal' => 50, 'sekolah_asal' => 100,
        // UID kartu RFID (dicetak pada kartu fisik, diisi manual admin).
        'nomor_rfid' => 64,
        // UserID mesin sidik jari (GEISA GX330), diisi manual admin.
        'fingerprint_uid' => 64,
    ];
}
