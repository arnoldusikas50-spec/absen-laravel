<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DataguruCrudHelpers;
use App\Http\Controllers\Concerns\DataguruFileHelpers;
use App\Http\Controllers\Concerns\DataguruImportHelpers;
use App\Http\Controllers\Concerns\DataguruJabatanHelpers;
use App\Models\DashboardModel;
use App\Models\DropdownModel;
use App\Models\JabatanGuruModel;
use App\Models\LogModel;
use App\Models\MasterModel;

/**
 * Comprehensive teacher management
 */
class DataguruController extends BaseController
{
    use DataguruCrudHelpers;
    use DataguruFileHelpers;
    use DataguruImportHelpers;
    use DataguruJabatanHelpers;

    protected MasterModel $masterModel;

    protected DashboardModel $dashboardModel;

    protected DropdownModel $dropdownModel;

    protected JabatanGuruModel $jabatanModel;

    protected LogModel $logModel;

    public function __construct()
    {
        parent::__construct();
        $this->masterModel = new MasterModel;
        $this->dashboardModel = new DashboardModel;
        $this->dropdownModel = new DropdownModel;
        $this->jabatanModel = new JabatanGuruModel;
        $this->logModel = new LogModel;
    }

    /**
     * Save Guru Profile Update
     */
    /**
     * Kolom master_guru yang boleh diubah via form edit (anti mass-assignment).
     */
    private const EDITABLE_GURU_FIELDS = [
        'nama_guru' => 100, 'email' => 100, 'nip' => 30, 'jenis_kelamin' => 2,
        // Basis eligibilitas kategori cuti + masa kerja (CutiKategoriService
        // membaca status_pegawai & tmt). Dapodik sync hanya menimpa bila
        // nilai sumbernya tidak kosong, jadi pengisian manual tetap berguna.
        'status_pegawai' => 50, 'tmt' => 10,
        // no_hp sengaja TIDAK ada di sini. Kolom itu milik Dapodik dan
        // ditimpa setiap sinkronisasi, jadi mengeditnya dari form hanya
        // memberi ilusi perubahan — lalu hilang saat sync berikutnya.
        // Nomor notifikasi WhatsApp ditangani terpisah lewat wa_number.
        'agama' => 30, 'api_key' => 100, 'no_ktp' => 20,
        'tempat_lahir' => 50, 'tgl_lahir' => 10, 'alamat_jalan' => 255,
        'kecamatan' => 50, 'kabupaten' => 50, 'provinsi' => 50, 'kode_pos' => 10,
        'telegram_id' => 50,
        // UID kartu RFID (dicetak pada kartu fisik, diisi manual admin).
        'nomor_rfid' => 64,
        // UserID mesin sidik jari (GEISA GX330), diisi manual admin.
        'fingerprint_uid' => 64,
    ];

    /** Nilai resmi status kepegawaian yang boleh tersimpan. */
    private const STATUS_PEGAWAI_OPSI = [
        'PNS', 'CPNS', 'PPPK', 'Guru Honor Sekolah', 'Tenaga Honor Sekolah',
    ];
}
