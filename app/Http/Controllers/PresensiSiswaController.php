<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PresensiSiswaCheckInOutHelpers;
use App\Http\Controllers\Concerns\PresensiSiswaCrudHelpers;
use App\Http\Controllers\Concerns\PresensiSiswaMonitoringHelpers;
use App\Http\Controllers\Concerns\PresensiSiswaRekapHelpers;
use App\Http\Controllers\Concerns\PresensiSiswaValidasiHelpers;
use App\Models\AttendanceSettingModel;
use App\Models\DashboardModel;
use App\Models\DropdownModel;
use App\Models\SiswaPresensiModel;

/**
 * PresensiSiswa Controller
 * Mengelola absensi harian siswa (masuk + keluar) — diakses Admin (role 1) dan Guru (role 2).
 *
 * Model data: tabel presensi_siswa
 *   - Satu record per siswa per hari (UNIQUE: id_siswa + tgl, key uq_ps_siswa_tgl)
 *   - jam_masuk  : waktu siswa masuk
 *   - jam_keluar : waktu siswa keluar
 *   - status     : HADIR | SAKIT | IZIN | ALPA | TANPA_KETERANGAN | BDR
 *       BDR = belajar dari rumah (mis. kelas X/XI diliburkan saat kelas XII
 *       ujian); dihitung sendiri di rekap dan tidak menurunkan persen hadir.
 */
class PresensiSiswaController extends BaseController
{
    use PresensiSiswaCheckInOutHelpers;
    use PresensiSiswaCrudHelpers;
    use PresensiSiswaMonitoringHelpers;
    use PresensiSiswaRekapHelpers;
    use PresensiSiswaValidasiHelpers;

    protected SiswaPresensiModel $presensiModel;

    protected DashboardModel $dashboardModel;

    protected DropdownModel $dropdownModel;

    protected AttendanceSettingModel $absenSettingModel;

    private const VALID_STATUS = ['HADIR', 'SAKIT', 'IZIN', 'ALPA', 'TANPA_KETERANGAN', 'BDR'];

    /** Status keterangan: tidak menyimpan jam kehadiran dan tidak dihitung hadir. */
    private const STATUS_TANPA_JAM = ['SAKIT', 'IZIN', 'ALPA', 'BDR'];

    public function __construct()
    {
        parent::__construct();
        $this->presensiModel = new SiswaPresensiModel;
        $this->dashboardModel = new DashboardModel;
        $this->dropdownModel = new DropdownModel;
        $this->absenSettingModel = new AttendanceSettingModel;
    }
}
