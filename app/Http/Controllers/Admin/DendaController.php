<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AttendancePenaltyHelpers;
use App\Http\Controllers\Admin\Concerns\DendaLaporanHelpers;
use App\Http\Controllers\Admin\Concerns\DendaPembayaranHelpers;
use App\Http\Controllers\Admin\Concerns\DendaRekapHelpers;
use App\Http\Controllers\Admin\Concerns\RekapPeriodeHelpers;
use App\Http\Controllers\BaseController;
use App\Models\AttendanceModel;
use App\Models\DashboardModel;

/**
 * Admin Controller untuk modul denda guru.
 *
 * Dipisahkan dari PresensiAdminController agar controller presensi tidak
 * terus membengkak. Helper yang dipakai bersama modul presensi inti
 * (penalti, patch tabel setting, periode rekap) tetap satu sumber lewat
 * trait di folder Concerns dan dipakai kedua controller.
 */
class DendaController extends BaseController
{
    use AttendancePenaltyHelpers;
    use DendaLaporanHelpers;
    use DendaPembayaranHelpers;
    use DendaRekapHelpers;
    use RekapPeriodeHelpers;

    protected AttendanceModel $attendanceModel;

    protected DashboardModel $dashboardModel;

    public function __construct()
    {
        parent::__construct();
        $this->attendanceModel = new AttendanceModel;
        $this->dashboardModel = new DashboardModel;
    }

    /**
     * Daftar Denda per Guru per Bulan
     */
}
